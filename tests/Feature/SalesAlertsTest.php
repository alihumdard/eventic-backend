<?php

namespace Tests\Feature;

use App\Mail\SalesAlert;
use App\Models\Event;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Section 8: sales alerts to organizers (each online sale, 50/80/100 %, category sold out) and payout notices. */
class SalesAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function buy(Event $event, int $cat, int $qty): void
    {
        $token = $this->postJson('/api/v1/reservations', ['event' => $event->slug, 'items' => [['category_id' => $cat, 'quantity' => $qty]]])->assertCreated()->json('data.token');
        $o = $this->postJson('/api/v1/orders', ['reservation' => $token, 'name' => 'Awa Test', 'email' => 'awa@example.com', 'phone' => '+22791234567'])->json('data');
        $this->postJson("/api/v1/orders/{$o['reference']}/pay?key={$o['key']}", ['provider' => 'wave', 'phone' => '+22791234567']);
        $this->travel(10)->seconds();
        $this->getJson("/api/v1/orders/{$o['reference']}?key={$o['key']}")->assertJsonPath('data.status', 'paid');
    }

    public function test_organizer_gets_sale_and_milestone_alerts(): void
    {
        Mail::fake();
        $event = Event::where('slug', 'forum-tech-niger-2027')->with('ticketCategories', 'organizer.user')->firstOrFail();
        $cats = $event->ticketCategories->sortBy('sort_order')->values();
        // Keep one category of 4 seats; the others hold no seats (left out of the capacity).
        $cats[0]->update(['quota' => 4, 'sold' => 0]);
        $cats->slice(1)->each->update(['quota' => 0, 'sold' => 0]);
        $organizer = $event->organizer->user;

        $this->buy($event, $cats[0]->id, 2);
        $keys = fn () => $organizer->fresh()->notifications->pluck('data.key')->all();
        $this->assertEqualsCanonicalizing(['sale_new', 'sales_milestone'], $keys());
        Mail::assertQueued(SalesAlert::class, fn ($m) => $m->key === 'sales_milestone' && $m->params['pct'] === 50 && $m->hasTo($organizer->email));

        $this->buy($event, $cats[0]->id, 2);
        // 100 % reached: "sold out" only (the 80 % step and the category notice are folded into it).
        $this->assertEqualsCanonicalizing(['sale_new', 'sales_milestone', 'sale_new', 'sold_out'], $keys());
        Mail::assertQueued(SalesAlert::class, 2);
        $this->assertSame([50, 80, 100], $event->fresh()->settings['alerts']['milestones']);

        // The organizer reads them in their language, under the "sales" tab.
        Sanctum::actingAs($organizer);
        $list = $this->getJson('/api/v1/me/notifications?kind=sales', ['X-Locale' => 'en'])->assertOk()->json();
        $this->assertSame(4, $list['meta']['counts']['sales']);
        $this->assertContains('Sold out!', array_column($list['data'], 'title'));

        // Turning sales alerts off stops the e-mails, not the in-app notices.
        $this->patchJson('/api/v1/me/notifications', ['event_updates' => true, 'promotions' => false, 'sales_alerts' => false])->assertOk()
            ->assertJsonPath('data.notification_prefs.sales_alerts', false);
    }

    public function test_payout_decisions_reach_the_organizer_in_app(): void
    {
        Mail::fake();
        $user = User::where('email', 'organizer@eventic.test')->first();
        $payout = Payout::create(['organizer_id' => $user->organizer->id, 'reference' => 'PO-TEST0001', 'amount' => 10000, 'method' => 'wave', 'account' => '+22790000000', 'status' => 'requested']);

        Sanctum::actingAs(User::where('email', 'admin@eventic.test')->first());
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/reject", ["note" => "Compte incorrect."])->assertOk();

        $n = $user->fresh()->notifications->first();
        $this->assertSame('payout', $n->data['kind']);
        $this->assertSame('payout_rejected', $n->data['key']);
        $this->assertSame('10 000 FCFA', $n->data['params']['amount']);
    }
}
