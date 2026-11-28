<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentModule;
use App\Models\EventBooking;
use App\Models\Module;
use App\Models\Order;
use App\Models\Payment;
use App\Models\StudentTutoringPackage;
use App\Models\TutoringPackage;
use App\Services\Receipts\ReceiptIssuerInterface;
use Illuminate\Support\Facades\DB;

class OrderFulfillmentService
{
    public function __construct(
        protected ReceiptIssuerInterface $receiptIssuer
    ) {}

    /**
     * Fulfill an order upon confirmed payment inside a database transaction.
     */
    public function fulfill(Order $order, Payment $payment): void
    {
        DB::transaction(function () use ($order, $payment) {
            // Re-check inside the transaction so duplicate webhooks and retries
            // cannot grant the same purchase twice.
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->isPaid() || $lockedPayment->isSuccessful()) {
                return;
            }

            // 1. Mark order and payment as paid
            $order->update([
                'status' => 'paid',
                'payment_method' => $payment->gateway,
                'paid_at' => now(),
            ]);

            $payment->update([
                'status' => 'successful',
                'paid_at' => now(),
            ]);

            // 2. Grant access to purchased items
            foreach ($order->items as $item) {
                $this->grantAccessForItem($order, $item, $payment);
            }

            // 3. Issue sequential numbered receipt
            $this->receiptIssuer->issue($payment);
        });
    }

    /**
     * Record the granted enrollment on the order item so checkout can deep-link into it.
     */
    protected function attachEnrollmentToOrderItem($item, Enrollment $enrollment): void
    {
        $meta = is_array($item->meta) ? $item->meta : [];
        $meta['enrollment_uuid'] = $enrollment->uuid;

        $item->update(['meta' => $meta]);
    }

    /**
     * Grant enrollment and module access based on item type.
     */
    protected function grantAccessForItem(Order $order, $item, ?Payment $payment = null): void
    {
        $user = $order->user;

        if ($item->item_type === 'course_bundle') {
            $course = Course::with('modules')->find($item->item_id);
            if (! $course) {
                return;
            }

            $enrollment = Enrollment::firstOrCreate(
                [
                    'user_id' => $user->id,
                    'course_id' => $course->id,
                ],
                [
                    'path_type' => 'standard',
                    'status' => 'active',
                    'progress_percent' => 0.00,
                ]
            );

            $this->attachEnrollmentToOrderItem($item, $enrollment);

            // Unlock all modules in this course bundle
            foreach ($course->modules as $mod) {
                EnrollmentModule::firstOrCreate(
                    [
                        'enrollment_id' => $enrollment->id,
                        'module_id' => $mod->id,
                    ],
                    [
                        'amount_paid_kes' => $mod->price_kes,
                        'unlocked_at' => now(),
                    ]
                );
            }
        } elseif ($item->item_type === 'module') {
            $module = Module::with('course')->find($item->item_id);
            if (! $module || ! $module->course) {
                return;
            }

            $enrollment = Enrollment::firstOrCreate(
                [
                    'user_id' => $user->id,
                    'course_id' => $module->course_id,
                ],
                [
                    'path_type' => 'standard',
                    'status' => 'active',
                    'progress_percent' => 0.00,
                ]
            );

            $this->attachEnrollmentToOrderItem($item, $enrollment);

            EnrollmentModule::firstOrCreate(
                [
                    'enrollment_id' => $enrollment->id,
                    'module_id' => $module->id,
                ],
                [
                    'amount_paid_kes' => $item->price_kes,
                    'unlocked_at' => now(),
                ]
            );
        } elseif ($item->item_type === 'bundle_upgrade') {
            $course = Course::with('modules')->find($item->item_id);
            if (! $course) {
                return;
            }

            $enrollment = Enrollment::where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->first();

            if ($enrollment) {
                $enrollment->update([
                    'path_type' => 'standard',
                    'status' => 'active',
                ]);
            } else {
                $enrollment = Enrollment::create([
                    'user_id' => $user->id,
                    'course_id' => $course->id,
                    'path_type' => 'standard',
                    'status' => 'active',
                ]);
            }

            $this->attachEnrollmentToOrderItem($item, $enrollment);

            // Unlock all modules for this course
            foreach ($course->modules as $mod) {
                EnrollmentModule::firstOrCreate(
                    [
                        'enrollment_id' => $enrollment->id,
                        'module_id' => $mod->id,
                    ],
                    [
                        'amount_paid_kes' => $mod->price_kes,
                        'unlocked_at' => now(),
                    ]
                );
            }

            activity()
                ->performedOn($enrollment)
                ->causedBy($user)
                ->withProperties(['order_id' => $order->id])
                ->log('Course bundle upgrade activated (upgraded to standard path)');
        } elseif ($item->item_type === 'assessment_package') {
            $course = Course::find($item->item_id);
            if (! $course) {
                return;
            }

            $enrollment = Enrollment::where('user_id', $user->id)
                ->where('course_id', $course->id)
                ->first();

            if (! $enrollment) {
                $enrollment = Enrollment::create([
                    'user_id' => $user->id,
                    'course_id' => $course->id,
                    'path_type' => 'validation',
                    'status' => 'active',
                    'progress_percent' => 0.00,
                ]);
            } else {
                $enrollment->update([
                    'path_type' => 'validation',
                    'status' => 'active',
                ]);
            }

            $this->attachEnrollmentToOrderItem($item, $enrollment);

            activity()
                ->performedOn($enrollment)
                ->causedBy($user)
                ->withProperties(['order_id' => $order->id, 'path_type' => 'validation'])
                ->log('Professional skills validation path activated');
        } elseif ($item->item_type === 'exam_retake_package') {
            $enrollment = Enrollment::where('user_id', $user->id)
                ->where('course_id', $item->item_id)
                ->first();

            if ($enrollment) {
                // Grant an additional 3 attempts
                $enrollment->increment('exam_attempt_limit', 3);

                activity()
                    ->performedOn($enrollment)
                    ->causedBy($user)
                    ->withProperties(['order_id' => $order->id, 'added_attempts' => 3])
                    ->log('Exam retake package activated (+3 attempts)');
            }
        } elseif ($item->item_type === 'bootcamp_booking') {
            $booking = EventBooking::find($item->item_id);
            if ($booking) {
                app(EventBookingService::class)->processPaymentConfirmation($booking, $order, $payment);
            }
        } elseif ($item->item_type === 'tutoring_package') {
            $package = TutoringPackage::find($item->item_id);
            if ($package) {
                $validityDays = $package->validity_days ?: 60;
                $studentPackage = StudentTutoringPackage::create([
                    'user_id' => $user->id,
                    'order_id' => $order->id,
                    'tutoring_package_id' => $package->id,
                    'instructor_id' => $package->instructor_id,
                    'course_id' => $package->course_id,
                    'total_credits' => $package->session_count,
                    'used_credits' => 0,
                    'remaining_credits' => $package->session_count,
                    'expires_at' => now()->addDays($validityDays),
                    'status' => 'active',
                ]);

                activity()
                    ->performedOn($studentPackage)
                    ->causedBy($user)
                    ->withProperties(['order_id' => $order->id, 'credits' => $package->session_count])
                    ->log('Tutoring package credits activated');
            }
        }
    }
}
