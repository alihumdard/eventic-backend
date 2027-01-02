<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** N1: the super admin's view of every event, cancelling one, and recording the refunds. */
class AdminEventTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_admin_lists_cancels_and_records_refunds(): void
    {
        Mail::fake();
        $event = Event::where('slug', 'forum-tech-niger-2027')->with('ticketCategories')->firstOrFail();
        $cat = $event->ticketCategories->sortBy('sort_order')->first()->id;
        $token = $this->postJson('/api/v1/reservations', ['event' => $event->slug, 'items' => [['category_id' => $cat, 'quantity' => 2]]])->json('data.token');
        $o = $this->postJson('/api/v1/orders', ['reservation' => $token, 'name' => 'Awa Test', 'email' => 'awa@example.com', 'phone' => '+22791234567'])->json('data');
        $this->postJson("/api/v1/orders/{$o['reference']}/pay?key={$o['key']}", ['provider' => 'airtel', 'phone' => '+22791234567']);
        $this->travel(10)->seconds();
        $this->getJson("/api/v1/orders/{$o['reference']}?key={$o['key']}")->assertJsonPath('data.status', 'paid');

        Sanctum::actingAs(User::where('email', 'admin@eventic.test')->first());
        $list = $this->getJson('/api/v1/admin/events?q=Forum')->assertOk()->json();
        $row = collect($list['data'])->firstWhere('id', $event->id);
        $this->assertSame(2, $row['sold']);
        $this->assertSame(Order::where('reference', $o['reference'])->value('subtotal'), $row['gross']);
        $this->assertTrue($row['cancellable']);
        $this->assertSame(Event::count(), $list['counts']['all']);

        $res = $this->postJson("/api/v1/admin/events/{$event->id}/cancel", ['reason' => 'Salle fermée par la mairie.'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('stats.tickets_voided', 2)->json();
        $this->assertSame('Salle fermée par la mairie.', $res['data']['cancellation']['reason']);
        $this->assertCount(1, $res['data']['refunds']);
        $this->assertSame(['due', 'airtel', '+22791234567'], [$res['data']['refunds'][0]['status'], $res['data']['refunds'][0]['provider'], $res['data']['refunds'][0]['payer_phone']]);
        $this->assertSame(1, $this->getJson('/api/v1/admin/events')->json('refunds_due'));

        $this->postJson("/api/v1/admin/orders/{$o['reference']}/refunded", [])->assertJsonValidationErrors('transaction_ref');
        $res = $this->postJson("/api/v1/admin/orders/{$o['reference']}/refunded", ['transaction_ref' => 'AM-REF-7781'])->assertOk()->json();
        $this->assertSame(['refunded', 'AM-REF-7781'], [$res['data']['refunds'][0]['status'], $res['data']['refunds'][0]['transaction_ref']]);
        $order = Order::where('reference', $o['reference'])->first();
        $this->assertSame('refunded', $order->status);
        $this->assertSame('refunded', $order->payments()->latest('id')->value('status'));
        $this->assertSame(0, $this->getJson('/api/v1/admin/events')->json('refunds_due'));

        // Twice, or an order of an event that is not cancelled, is refused.
        $this->postJson("/api/v1/admin/orders/{$o['reference']}/refunded", ['transaction_ref' => 'X'])->assertJsonValidationErrors('transaction_ref');
    }

    public function test_only_the_super_admin(): void
    {
        foreach (['organizer@eventic.test', 'buyer@eventic.test', 'gate@eventic.test'] as $email) {
            Sanctum::actingAs(User::where('email', $email)->first());
            $this->getJson('/api/v1/admin/events')->assertForbidden();
            $this->postJson('/api/v1/admin/events/1/cancel', ['reason' => 'Pas autorisé'])->assertForbidden();
        }
    }
}
