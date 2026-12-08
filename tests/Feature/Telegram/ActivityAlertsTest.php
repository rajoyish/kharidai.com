<?php

use App\Enums\SignUpMethod;
use App\Events\AccountCreated;
use App\Events\OrderReceived;
use App\Exceptions\AdminAlertNotDelivered;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Telegram\AdminBot\ActivityAlerts;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Features;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;

beforeEach(function () {
    $admin = User::factory()->create(['is_admin' => true]);
    config([
        'telegram.bot.enabled' => true,
        'telegram.bot.token' => 'bot-token',
        'telegram.bot.webhook_secret' => 'hook-secret',
        'telegram.bot.webhook_path_token' => 'path-token',
        'telegram.admin.telegram_id' => 111,
        'telegram.admin.website_user_id' => $admin->id,
    ]);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    Mail::fake();
    Notification::fake();
});

/**
 * Every admin alert the bot sent.
 *
 * @return list<Request>
 */
function activityAlerts(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))
        ->values()
        ->all();
}

function signInWithGoogle(string $email): void
{
    $googleUser = (new GoogleUser)->map(['id' => '1234567890', 'name' => 'Asha Gurung', 'email' => $email, 'avatar' => null]);
    $provider = Mockery::mock('Laravel\Socialite\Contracts\Provider');
    $provider->shouldReceive('user')->andReturn($googleUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    test()->get('/auth/google/callback');
}

it('tells the admin about an account made with the registration form, without the password', function () {
    $this->skipUnlessFortifyHas(Features::registration());

    $this->post(route('register.store'), [
        'name' => 'Asha Gurung',
        'email' => 'asha@example.com',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
    ]);

    $alerts = activityAlerts();
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]['chat_id'])->toBe(111)
        ->and($alerts[0]['text'])->toContain('New account', 'Asha Gurung', 'asha@example.com', 'Email and password')
        ->and($alerts[0]['text'])->not->toContain('correct-horse-battery');
});

it('tells the admin about an account made by a first Google sign-in', function () {
    signInWithGoogle('asha@example.com');

    $alerts = activityAlerts();
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]['text'])->toContain('asha@example.com', 'Signed up with Google');
});

it('stays quiet when an existing account signs in with Google', function () {
    User::factory()->create(['email' => 'asha@example.com']);

    signInWithGoogle('asha@example.com');

    expect(activityAlerts())->toBe([]);
});

it('tells the admin about a new order with what triage needs', function () {
    $customer = User::factory()->create(['name' => 'Asha Gurung', 'email' => 'asha@example.com']);
    $variant = ProductVariant::factory()->for(Product::factory()->state(['title' => 'Streaming Plus']))->create(['name' => '1 month', 'price_npr' => 1500]);
    CartItem::factory()->for(Cart::factory()->state(['user_id' => $customer->id]))->for($variant, 'productVariant')->create(['quantity' => 2]);

    $this->actingAs($customer)->post('/checkout', ['additional_data' => 'my private note']);

    $order = Order::query()->sole();
    $alerts = activityAlerts();
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]['text'])->toContain($order->order_number, 'Asha Gurung', 'asha@example.com', 'Streaming Plus · 1 month × 2 — Rs. 3,000', 'Total <b>Rs. 3,000</b>', 'awaiting Rs. 3,000')
        ->and($alerts[0]['text'])->not->toContain('my private note');
});

it('links the order alert to the order in admin', function () {
    URL::forceRootUrl('https://shop.example');
    $order = Order::factory()->create();

    app(ActivityAlerts::class)->orderReceived(new OrderReceived($order));

    expect(activityAlerts()[0]['reply_markup']['inline_keyboard'][0][0]['url'])->toBe(route('admin.orders.show', $order->uuid));
});

it('sends sign-up and order alerts from the queue, never during the request', function () {
    Queue::fake();

    signInWithGoogle('asha@example.com');
    CartItem::factory()->for(Cart::factory()->state(['user_id' => User::query()->where('email', 'asha@example.com')->value('id')]))->create();
    $this->post('/checkout')->assertRedirect();

    expect(activityAlerts())->toBe([]);
    Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === ActivityAlerts::class && $job->method === 'accountCreated');
    Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === ActivityAlerts::class && $job->method === 'orderReceived');
});

it('retries an alert Telegram did not take, and sends it only once', function () {
    $user = User::factory()->create();
    $event = new AccountCreated($user, SignUpMethod::Email);
    Http::swap(new HttpFactory);
    Http::fakeSequence('*')
        ->pushStatus(502)
        ->push(['ok' => true, 'result' => ['message_id' => 1]]);

    expect(fn () => app(ActivityAlerts::class)->accountCreated($event))->toThrow(AdminAlertNotDelivered::class);

    app(ActivityAlerts::class)->accountCreated($event);
    app(ActivityAlerts::class)->accountCreated($event);

    expect(activityAlerts())->toHaveCount(2);
});

it('sends nothing while the admin bot is switched off', function () {
    config(['telegram.bot.enabled' => false]);

    app(ActivityAlerts::class)->orderReceived(new OrderReceived(Order::factory()->create()));

    Http::assertNothingSent();
});
