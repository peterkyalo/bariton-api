<?php

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\OrderFulfillmentService;
use Database\Seeders\CoursesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(SettingsSeeder::class);
    $this->seed(CoursesSeeder::class);

    Mail::fake();
    Storage::fake('local');
    Storage::fake('public');
});

test('paid course order exposes the enrollment uuid used by start learning', function () {
    $student = User::factory()->create(['status' => 'active']);
    $student->assignRole('student');

    $course = Course::where('slug', 'classical-piano-mastery')->firstOrFail();

    Sanctum::actingAs($student);

    $orderResponse = $this->postJson('/api/v1/orders', [
        'item_type' => 'course_bundle',
        'item_id' => $course->id,
    ])->assertStatus(201);

    $order = Order::where('uuid', $orderResponse->json('order.uuid'))->firstOrFail();

    $payment = Payment::create([
        'order_id' => $order->id,
        'user_id' => $student->id,
        'gateway' => 'stripe',
        'currency' => 'KES',
        'reference' => 'PAY-START-LEARNING-'.uniqid(),
        'amount_kes' => $order->total_kes,
        'status' => 'completed',
        'paid_at' => now(),
    ]);

    app(OrderFulfillmentService::class)->fulfill($order, $payment);

    $enrollment = Enrollment::where('user_id', $student->id)
        ->where('course_id', $course->id)
        ->firstOrFail();

    $orderItem = $order->items()->firstOrFail();
    expect($orderItem->meta['enrollment_uuid'])->toBe($enrollment->uuid);

    $this->getJson("/api/v1/orders/{$order->uuid}")
        ->assertOk()
        ->assertJsonPath('order.items.0.meta.enrollment_uuid', $enrollment->uuid);
});

test('student can download the issued receipt as a pdf', function () {
    $student = User::factory()->create(['status' => 'active']);
    $student->assignRole('student');

    $course = Course::where('slug', 'classical-piano-mastery')->firstOrFail();

    Sanctum::actingAs($student);

    $orderResponse = $this->postJson('/api/v1/orders', [
        'item_type' => 'course_bundle',
        'item_id' => $course->id,
    ])->assertStatus(201);

    $order = Order::where('uuid', $orderResponse->json('order.uuid'))->firstOrFail();

    $payment = Payment::create([
        'order_id' => $order->id,
        'user_id' => $student->id,
        'gateway' => 'stripe',
        'currency' => 'KES',
        'reference' => 'PAY-RECEIPT-'.uniqid(),
        'amount_kes' => $order->total_kes,
        'status' => 'completed',
        'paid_at' => now(),
    ]);

    app(OrderFulfillmentService::class)->fulfill($order, $payment);

    $receipt = $order->fresh()->receipt;
    expect($receipt)->not->toBeNull();

    $response = $this->actingAs($student)
        ->get("/api/v1/student/receipts/{$receipt->uuid}/download")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    expect($response->streamedContent())->toStartWith('%PDF');
});
