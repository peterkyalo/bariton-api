<?php

use App\Models\ChunkedUpload;
use App\Models\DataExportRequest;
use App\Models\ExamAttemptAnswer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Rubric;
use App\Models\User;
use App\Services\EventReminderService;
use App\Services\MediaStreamService;
use App\Services\Payments\PayPalPaymentGateway;
use App\Services\TutoringExpiryService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

test('session login still requires a code for confirmed two-factor users', function () {
    $google2fa = new Google2FA;
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create([
        'password' => Hash::make('Password123!'),
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ]);
    $user->assignRole('student');

    $this->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => 'Password123!',
    ])->assertOk()->assertJsonPath('two_factor', true);

    $this->postJson('/api/v1/auth/two-factor-challenge', [
        'code' => $google2fa->getCurrentOtp($secret),
    ])->assertOk()->assertJsonPath('message', 'Two-factor authentication successful.');
});

test('the health endpoint skips stateful session middleware', function () {
    $request = Request::create('/api/v1/health', 'GET');
    $route = Route::getRoutes()->match($request);
    $middleware = app('router')->gatherRouteMiddleware($route);

    expect($middleware)
        ->not->toContain(StartSession::class)
        ->and($middleware)->not->toContain(EnsureFrontendRequestsAreStateful::class);

    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertJsonPath('status', 'healthy');
});

test('media responses never reflect an untrusted origin with credentials', function () {
    $response = $this->withHeaders(['Origin' => 'https://evil.example'])
        ->getJson('/api/v1/media/lessons/not-a-real-uuid');

    $response->assertHeaderMissing('Access-Control-Allow-Origin');
    $response->assertHeaderMissing('Access-Control-Allow-Credentials');
});

test('the scheduler calls methods that exist', function () {
    expect(method_exists(TutoringExpiryService::class, 'expireUnusedPackages'))->toBeTrue();
    expect(method_exists(EventReminderService::class, 'sendRemindersForEvent'))->toBeTrue();
});

test('exam answers get a signed stream url from the exam answer endpoint', function () {
    $answer = new ExamAttemptAnswer(['uuid' => (string) Str::uuid()]);

    $url = app(MediaStreamService::class)->generateSignedExamAnswerStreamUrl($answer->uuid);

    expect($url)->toContain('/api/v1/media/exam-answers/'.$answer->uuid);
});

test('live paypal capture verification does not trust a client payload', function () {
    config()->set('services.paypal.client_id', 'real_client_id');
    config()->set('services.paypal.client_secret', 'real_client_secret');

    Http::fake([
        'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'token'], 200),
        'api-m.sandbox.paypal.com/v2/checkout/orders/*' => Http::response(['status' => 'CREATED'], 200),
    ]);

    $payment = new Payment(['paypal_order_id' => 'ORDER-123']);
    $result = app(PayPalPaymentGateway::class)->verifyCapturedPayment($payment, [
        'id' => 'FAKE-CAPTURE',
        'status' => 'COMPLETED',
    ]);

    expect($result->success)->toBeFalse();
});

test('paypal webhooks remain accepted in test mode without signature headers', function () {
    $response = $this->postJson('/api/v1/webhooks/paypal', [
        'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
        'resource' => [
            'id' => 'CAP-TEST',
            'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER-TEST']],
        ],
    ]);

    $response->assertOk()->assertJson(['received' => true]);
});

test('instructors can update rubric criteria through the api', function () {
    $instructor = User::factory()->create();
    $instructor->assignRole('instructor');
    $rubric = Rubric::create([
        'instructor_id' => $instructor->id,
        'title' => 'Old title',
        'total_points' => 10,
        'is_template' => true,
    ]);

    $response = $this->actingAs($instructor)->putJson("/api/v1/instructor/rubrics/{$rubric->uuid}", [
        'title' => 'Updated title',
        'criteria' => [
            [
                'title' => 'Pitch',
                'max_points' => 20,
                'levels' => [
                    ['title' => 'Excellent', 'points' => 20],
                    ['title' => 'Needs work', 'points' => 5],
                ],
            ],
        ],
    ]);

    $response->assertOk()->assertJsonPath('rubric.title', 'Updated title');
    expect($rubric->refresh()->total_points)->toBe(20);
    expect($rubric->criteria)->toHaveCount(1);
});

test('confirmed two-factor users can regenerate recovery codes', function () {
    $user = User::factory()->create([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['old-code'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $response = $this->actingAs($user)->postJson('/api/v1/me/two-factor-recovery-codes');

    $response->assertOk()->assertJsonCount(8, 'recovery_codes');
    expect($response->json('recovery_codes'))->not->toContain('old-code');
});

test('stripe confirmation cannot grant access from an unverified client claim', function () {
    config()->set('services.stripe.secret', 'sk_live_confirmation_test');

    Http::fake([
        'api.stripe.com/v1/payment_intents/*' => Http::response([
            'id' => 'pi_unpaid',
            'object' => 'payment_intent',
            'status' => 'pending',
            'amount' => 720000,
            'currency' => 'kes',
        ]),
    ]);

    $student = User::factory()->create();
    $student->assignRole('student');

    $order = Order::create([
        'user_id' => $student->id,
        'status' => 'pending',
        'total_kes' => 720000,
        'currency' => 'KES',
        'expires_at' => now()->addMinutes(30),
    ]);

    Payment::create([
        'order_id' => $order->id,
        'user_id' => $student->id,
        'gateway' => 'stripe',
        'amount_kes' => 720000,
        'status' => 'pending',
        'stripe_payment_intent_id' => 'pi_unpaid',
    ]);

    $this->actingAs($student)
        ->postJson("/api/v1/orders/{$order->uuid}/pay/stripe/confirm")
        ->assertStatus(422);

    expect($order->fresh()->status)->toBe('pending');
    expect(Payment::where('order_id', $order->id)->firstOrFail()->status)->toBe('pending');
});

test('only the owning student can resume or complete a chunked upload', function () {
    $owner = User::factory()->create();
    $owner->assignRole('student');
    $other = User::factory()->create();
    $other->assignRole('instructor');

    $upload = ChunkedUpload::create([
        'user_id' => $owner->id,
        'original_filename' => 'performance.mp4',
        'mime_type' => 'video/mp4',
        'file_size_bytes' => 2048,
        'chunk_size_bytes' => 1024,
        'total_chunks' => 2,
    ]);

    $this->actingAs($owner)
        ->getJson("/api/v1/uploads/chunked/{$upload->uuid}/status")
        ->assertOk();

    $this->actingAs($other)
        ->getJson("/api/v1/uploads/chunked/{$upload->uuid}/status")
        ->assertNotFound();

    $this->actingAs($other)
        ->postJson("/api/v1/uploads/chunked/{$upload->uuid}/complete")
        ->assertNotFound();

    $upload->update(['expires_at' => now()->subMinute()]);

    $this->actingAs($owner)
        ->getJson("/api/v1/uploads/chunked/{$upload->uuid}/status")
        ->assertStatus(410);
});

test('expired personal data exports are no longer downloadable', function () {
    Storage::fake('local');
    Storage::disk('local')->put('exports/expired.json', '{"name":"Test"}');

    $user = User::factory()->create();
    $export = DataExportRequest::create([
        'user_id' => $user->id,
        'status' => 'completed',
        'file_path' => 'exports/expired.json',
        'expires_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->getJson("/api/v1/me/data-exports/{$export->id}/download")
        ->assertNotFound();

    expect(Storage::disk('local')->exists('exports/expired.json'))->toBeFalse();
    expect($export->fresh()->status)->toBe('expired');
});

test('paypal webhooks match the signed order instead of an unrelated capture reference', function () {
    $student = User::factory()->create();
    $student->assignRole('student');

    $order = Order::create([
        'user_id' => $student->id,
        'status' => 'pending',
        'total_kes' => 720000,
        'currency' => 'KES',
        'expires_at' => now()->addMinutes(30),
    ]);

    $matching = Payment::create([
        'order_id' => $order->id,
        'user_id' => $student->id,
        'gateway' => 'paypal',
        'amount_kes' => 720000,
        'status' => 'pending',
        'paypal_order_id' => 'ORDER-MATCH',
        'reference' => 'CAP-MATCH',
    ]);

    $unrelated = Payment::create([
        'order_id' => $order->id,
        'user_id' => $student->id,
        'gateway' => 'paypal',
        'amount_kes' => 720000,
        'status' => 'pending',
        'paypal_order_id' => 'ORDER-OTHER',
        'reference' => 'CAP-OTHER',
    ]);

    $this->postJson('/api/v1/webhooks/paypal', [
        'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
        'resource' => [
            'id' => 'CAP-OTHER',
            'status' => 'COMPLETED',
            'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER-MATCH']],
        ],
    ])->assertOk();

    expect($matching->fresh()->status)->toBe('successful');
    expect($unrelated->fresh()->status)->toBe('pending');
});
