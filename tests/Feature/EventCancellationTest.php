<?php

namespace Tests\Feature;

use App\Mail\EventCancelled;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use App\Services\Ticketing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Cancelling an event with sales (section 10 "cancel events", section 11 "void on cancellation"). */
class EventCancellationTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = Event::where('slug', 'concert-live-nuit-de-lafrobeat')->with('ticketCategories')->firstOrFail();
    }

    private function category(): int
    {
        return $this->event->ticketCategories->sortBy('sort_order')->first()->id;
    }

    /** Reserve + order; pays with the sandbox when $pay. Returns [reference, key]. */
    private function order(string $locale, bool $pay, string $phone = '+22790112233'): array
    {
        $h = ['X-Locale' => $locale];
        $token = $this->postJson('/api/v1/reservations', ['event' => $this->event->slug, 'items' => [['category_id' => $this->category(), 'quantity' => 2]]], $h)->json('data.token');
        $o = $this->postJson('/api/v1/orders', ['reservation' => $token, 'name' => 'Client Test', 'email' => "client.$locale.".uniqid().'@example.com', 'phone' => $phone], $h)->assertCreated()->json('data');
        $this->postJson("/api/v1/orders/{$o['reference']}/pay?key={$o['key']}", ['provider' => 'wave', 'phone' => $phone], $h)->assertOk();
        if ($pay) {
            $this->travel(10)->seconds();
            $this->getJson("/api/v1/orders/{$o['reference']}?key={$o['key']}", $h)->assertJsonPath('data.status', 'paid');
        }

        return [$o['reference'], $o['key']];
    }

    public function test_organizer_cancels_an_event_with_sales(): void
    {
        [$frRef] = $this->order('fr', true);
        [$enRef] = $this->order('en', true);
        [$lateRef, $lateKey] = $this->order('fr', false); // payment still waiting on the buyer's phone
        Mail::fake();

        $organizer = User::where('email', 'organizer@eventic.test')->first();
        $balanceBefore = $organizer->organizer->balance();
        $paid = Order::whereIn('reference', [$frRef, $enRef])->get();
        $net = (int) $paid->sum(fn ($o) => $o->subtotal - $o->commission_amount);
        $qr = app(Ticketing::class)->qrPayload($paid->first()->tickets()->first());

        Sanctum::actingAs($organizer);
        // With sales, going back to draft is refused: the event must be cancelled instead.
        $this->postJson("/api/v1/organizer/events/{$this->event->id}/unpublish")->assertStatus(422);
        $this->postJson("/api/v1/organizer/events/{$this->event->id}/cancel", ['reason' => ''])->assertJsonValidationErrors('reason');

        $res = $this->postJson("/api/v1/organizer/events/{$this->event->id}/cancel", ['reason' => "L'artiste est malade."], ['X-Locale' => 'fr'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->json();
        $this->assertSame(4, $res['stats']['tickets_voided']);
        $this->assertSame(2, $res['stats']['orders_paid']);
        $this->assertSame(1, $res['stats']['orders_unpaid_cancelled']);
        $this->assertSame((int) $paid->sum('total'), $res['stats']['refund_total']);

        // Tickets void, paid orders kept (money to refund), the waiting order cancelled.
        $this->assertSame(0, $this->event->tickets()->where('status', 'valid')->count());
        $this->assertSame(['paid', 'paid'], Order::whereIn('reference', [$frRef, $enRef])->pluck('status')->all());
        $this->assertSame('cancelled', Order::where('reference', $lateRef)->value('status'));

        // The organizer's earnings on the event are taken back.
        $this->assertSame($balanceBefore - $net, $organizer->organizer->fresh()->balance());
        $this->assertSame(2, AuditLog::where('action', 'order.refund_needed')->count());

        // Each buyer is told in their language.
        Mail::assertQueued(EventCancelled::class, 2);
        app()->setLocale('en'); // the subject is read outside the mailer, which would switch the locale itself
        Mail::assertQueued(EventCancelled::class, fn (EventCancelled $m) => $m->order->reference === $enRef && $m->locale === 'en'
            && str_contains($m->render(), 'artiste est malade')
            && str_contains($m->envelope()->subject, 'Event cancelled'));

        // The gate refuses the tickets.
        Sanctum::actingAs(User::where('email', 'gate@eventic.test')->first());
        $this->postJson('/api/v1/scan/validate', ['event_id' => $this->event->id, 'code' => $qr])->assertJsonPath('result', 'void');

        // No more sales, online or at the box office; the public page says it is cancelled.
        $this->postJson('/api/v1/reservations', ['event' => $this->event->slug, 'items' => [['category_id' => $this->category(), 'quantity' => 1]]])->assertNotFound();
        $this->getJson("/api/v1/events/{$this->event->slug}")->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.is_on_sale', false);
        Sanctum::actingAs(User::where('email', 'boxoffice@eventic.test')->first());
        $this->postJson('/api/v1/pos/session', ['event_id' => $this->event->id])->assertStatus(422);

        // A payment approved after the cancellation issues no ticket and is flagged for a refund.
        // (the order is closed, so the every-minute poller is what asks the provider again)
        $this->travel(10)->seconds();
        app(\App\Payments\PaymentGateway::class)->pollPending();
        $this->getJson("/api/v1/orders/{$lateRef}?key={$lateKey}")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(0, Order::where('reference', $lateRef)->first()->tickets()->count());
        $this->assertTrue(AuditLog::where('action', 'payment.refund_needed')->exists());

        // Twice is refused.
        Sanctum::actingAs($organizer);
        $this->postJson("/api/v1/organizer/events/{$this->event->id}/cancel", ['reason' => 'Encore une fois'])->assertJsonValidationErrors('reason');
    }

    public function test_only_the_events_organizer_can_cancel(): void
    {
        Sanctum::actingAs(User::where('email', 'buyer@eventic.test')->first());
        $this->postJson("/api/v1/organizer/events/{$this->event->id}/cancel", ['reason' => 'Pas mon événement'])->assertForbidden();
        Sanctum::actingAs(User::where('email', 'gate@eventic.test')->first());
        $this->postJson("/api/v1/organizer/events/{$this->event->id}/cancel", ['reason' => 'Pas mon événement'])->assertForbidden();
        $this->assertSame('published', $this->event->fresh()->status);
    }
}
