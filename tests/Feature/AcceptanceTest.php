<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\OrderTickets;
use App\Models\Event;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Ticketing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The four acceptance criteria of the architecture document (section 14), run against the seeded
 * data in the separate `eventic_test` database, with the payment sandbox standing in for providers.
 *
 *   php artisan test --filter=AcceptanceTest
 */
class AcceptanceTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = Event::where('slug', 'concert-live-nuit-de-lafrobeat')->with('ticketCategories')->firstOrFail();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function category(int $i = 0): int
    {
        return $this->event->ticketCategories->sortBy('sort_order')->values()[$i]->id;
    }

    /** Online purchase through the public API, as the checkout page does it. Returns the paid order. */
    private function buyOnline(string $provider, string $locale, int $quantity = 2): Order
    {
        $h = ['X-Locale' => $locale, 'Accept' => 'application/json'];
        $reservation = $this->postJson('/api/v1/reservations', [
            'event' => $this->event->slug,
            'items' => [['category_id' => $this->category(), 'quantity' => $quantity]],
        ], $h)->assertCreated()->json('data.token');

        $order = $this->postJson('/api/v1/orders', [
            'reservation' => $reservation,
            'name' => 'Acheteur Test',
            'email' => "acheteur.$provider.$locale@example.com",
            'phone' => '+227 90 11 22 33',
        ], $h)->assertCreated()->json('data');

        $this->postJson("/api/v1/orders/{$order['reference']}/pay?key={$order['key']}", ['provider' => $provider, 'phone' => '+22790112233'], $h)
            ->assertOk()->assertJsonPath('data.status', 'pending');

        // The buyer approves on the phone; the checkout page polls GET /orders/{ref} until it is paid.
        $this->travel(10)->seconds();
        $this->getJson("/api/v1/orders/{$order['reference']}?key={$order['key']}", $h)->assertOk()->assertJsonPath('data.status', 'paid');

        return Order::where('reference', $order['reference'])->firstOrFail();
    }

    /** 1. A buyer can buy online with each supported provider (sandbox) and gets the QR e-tickets by e-mail in FR or EN. */
    public function test_buyer_buys_with_each_provider_and_receives_qr_tickets_by_email(): void
    {
        Mail::fake();
        $ticketing = app(Ticketing::class);

        foreach (config('eventic.payment_providers') as $i => $provider) {
            $locale = $i % 2 ? 'en' : 'fr';
            $order = $this->buyOnline($provider, $locale);

            $this->assertSame($provider, $order->payments()->where('status', 'success')->value('provider'));
            $tickets = $order->tickets()->get();
            $this->assertCount(2, $tickets, "$provider: one ticket per seat");
            foreach ($tickets as $t) {
                $this->assertMatchesRegularExpression('/^EVT1\.[A-Z0-9]{10}\.[a-f0-9]+$/', $ticketing->qrPayload($t));
            }

            Mail::assertQueued(OrderTickets::class, function (OrderTickets $m) use ($order, $locale) {
                if ($m->order->id !== $order->id || $m->locale !== $locale || ! $m->hasTo($order->buyer_email)) {
                    return false;
                }
                $html = $m->render();
                $expect = $locale === 'fr' ? 'Vos billets' : 'Your tickets';

                return str_contains($html, $order->reference) && str_contains($m->envelope()->subject, $expect)
                    && count($m->attachments()) === 1; // the PDF with the QR codes
            });
        }
    }

    /** A refused payment (sandbox number ending 0000) issues no ticket and sends no mail. */
    public function test_refused_payment_issues_nothing(): void
    {
        Mail::fake();
        $h = ['X-Locale' => 'fr'];
        $token = $this->postJson('/api/v1/reservations', ['event' => $this->event->slug, 'items' => [['category_id' => $this->category(), 'quantity' => 1]]], $h)->json('data.token');
        $order = $this->postJson('/api/v1/orders', ['reservation' => $token, 'name' => 'Refus Test', 'email' => 'refus@example.com', 'phone' => '+22790000000'], $h)->json('data');
        $this->postJson("/api/v1/orders/{$order['reference']}/pay?key={$order['key']}", ['provider' => 'wave', 'phone' => '+22790000000'], $h)->assertOk();
        $this->travel(10)->seconds();
        $this->getJson("/api/v1/orders/{$order['reference']}?key={$order['key']}", $h)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.payment.status', 'failed');

        $this->assertSame(0, Ticket::whereHas('order', fn ($q) => $q->where('reference', $order['reference']))->count());
        Mail::assertNothingQueued();
    }

    /** 2. Box office staff can sell and print a ticket in under 30 seconds (two API calls: sale, then the thermal PDF). */
    public function test_box_office_sells_and_prints_a_ticket_in_under_30_seconds(): void
    {
        Sanctum::actingAs($this->user('boxoffice@eventic.test'));
        $this->postJson('/api/v1/pos/session', ['event_id' => $this->event->id, 'opening_float' => 10000])->assertSuccessful();

        $started = microtime(true);
        $sale = $this->postJson('/api/v1/pos/orders', ['items' => [$this->category() => 1], 'payment' => 'cash'])
            ->assertCreated()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.tickets', 1)->json('data');
        $pdf = $this->get("/api/v1/pos/orders/{$sale['reference']}/tickets.pdf?format=thermal");
        $elapsed = microtime(true) - $started;

        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertLessThan(30, $elapsed, 'sale + print must fit in 30 s');
        fwrite(STDERR, sprintf("\n  box office: sale + thermal print answered in %.2f s (server side)\n", $elapsed));
    }

    /** 3. A ticket scanned twice is refused the second time, online and offline. */
    public function test_ticket_scanned_twice_is_rejected_online_and_offline(): void
    {
        $order = $this->buyOnline('wave', 'fr', 3);
        [$a, $b, $c] = $order->tickets()->get()->all();
        $qr = fn (Ticket $t) => app(Ticketing::class)->qrPayload($t);

        Sanctum::actingAs($this->user('gate@eventic.test'));

        // Online: first scan lets in, the second is refused.
        $this->postJson('/api/v1/scan/validate', ['event_id' => $this->event->id, 'code' => $qr($a)])->assertOk()->assertJsonPath('result', 'valid');
        $this->postJson('/api/v1/scan/validate', ['event_id' => $this->event->id, 'code' => $qr($a)])->assertOk()->assertJsonPath('result', 'already_used');
        // The 10-character code typed by hand is refused too.
        $this->postJson('/api/v1/scan/validate', ['event_id' => $this->event->id, 'code' => $a->code])->assertJsonPath('result', 'already_used');

        // Offline: two gates let the same ticket in without network; on sync the earliest scan wins.
        $t0 = now()->subMinutes(5);
        $results = $this->postJson('/api/v1/scan/sync', ['event_id' => $this->event->id, 'device_id' => 'gate-2', 'scans' => [
            ['code' => $qr($b), 'scanned_at' => $t0->copy()->addSeconds(40)->toIso8601String()],
        ]])->assertOk()->json('results');
        $this->assertSame('valid', $results[0]['result']);
        $results = $this->postJson('/api/v1/scan/sync', ['event_id' => $this->event->id, 'device_id' => 'gate-3', 'scans' => [
            ['code' => $qr($b), 'scanned_at' => $t0->toIso8601String()], // earlier: becomes the valid one
            ['code' => $qr($c), 'scanned_at' => $t0->toIso8601String()],
            ['code' => $qr($c), 'scanned_at' => $t0->copy()->addSeconds(5)->toIso8601String()], // same phone, twice
        ]])->assertOk()->json('results');
        $this->assertSame(['valid', 'valid', 'already_used'], array_column($results, 'result'));
        $this->assertSame(1, \App\Models\Scan::whereHas('ticket', fn ($q) => $q->whereKey($b->id))->where('result', 'valid')->count(), 'one valid entry per ticket');

        // An offline scan of a ticket already used online is refused at sync.
        $results = $this->postJson('/api/v1/scan/sync', ['event_id' => $this->event->id, 'scans' => [
            ['code' => $qr($a), 'scanned_at' => now()->toIso8601String()],
        ]])->json('results');
        $this->assertSame('already_used', $results[0]['result']);

        // The offline list holds hashes only, never the ticket codes.
        $manifest = $this->getJson("/api/v1/scan/{$this->event->id}/manifest")->assertOk()->json('tickets');
        $this->assertContains(hash('sha256', $a->code), array_column($manifest, 0));
        $this->assertStringNotContainsString($a->code, json_encode($manifest));
    }

    /** 4. Organizer dashboard totals match the sum of paid orders and the 3 % commission. */
    public function test_organizer_dashboard_matches_paid_orders_and_commission(): void
    {
        // Online sales on each provider, a box office sale, and an unpaid order that must not count.
        foreach (['wave', 'airtel'] as $p) {
            $this->buyOnline($p, 'fr', 2);
        }
        Sanctum::actingAs($this->user('boxoffice@eventic.test'));
        $this->postJson('/api/v1/pos/session', ['event_id' => $this->event->id])->assertSuccessful();
        $this->postJson('/api/v1/pos/orders', ['items' => [$this->category(1) => 3], 'payment' => 'cash'])->assertCreated();
        $token = $this->postJson('/api/v1/reservations', ['event' => $this->event->slug, 'items' => [['category_id' => $this->category(), 'quantity' => 1]]])->json('data.token');
        $this->postJson('/api/v1/orders', ['reservation' => $token, 'name' => 'Pas payé', 'email' => 'unpaid@example.com', 'phone' => '+22790998877'])->assertCreated();

        $organizer = $this->user('organizer@eventic.test');
        $paid = Order::where('status', 'paid')->whereHas('event', fn ($q) => $q->where('organizer_id', $organizer->organizer->id))->get();
        $this->assertGreaterThanOrEqual(3, $paid->count());
        $this->assertSame(3.0, (float) $organizer->organizer->effectiveCommissionRate());
        foreach ($paid as $o) {
            $this->assertSame((int) round($o->subtotal * 0.03), (int) $o->commission_amount, "commission of {$o->reference}");
        }
        $gross = (int) $paid->sum('subtotal');
        $commission = (int) $paid->sum('commission_amount');

        Sanctum::actingAs($organizer);
        $totals = $this->getJson('/api/v1/organizer/dashboard?days=365')->assertOk()->json('stats');
        $this->assertSame($gross, $totals['gross_revenue']);
        $this->assertSame($gross - $commission, $totals['net_earnings']);

        // The balance the organizer can withdraw is the same net amount (ledger, append-only).
        $this->assertSame($gross - $commission, $organizer->organizer->fresh()->balance());
    }

    /** Roles: each staff account only reaches its own tools. */
    public function test_roles_are_enforced(): void
    {
        Sanctum::actingAs($this->user('gate@eventic.test'));
        $this->getJson('/api/v1/pos')->assertForbidden();
        $this->getJson('/api/v1/admin/dashboard')->assertForbidden();
        Sanctum::actingAs($this->user('boxoffice@eventic.test'));
        $this->getJson('/api/v1/scan')->assertForbidden();
        Sanctum::actingAs($this->user('buyer@eventic.test'));
        $this->getJson('/api/v1/organizer/dashboard')->assertForbidden();
        $this->assertSame(Role::SuperAdmin, $this->user('admin@eventic.test')->role);
    }
}
