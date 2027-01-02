<?php

namespace Tests\Feature;

use App\Mail\ContactReceived;
use App\Models\ContactMessage;
use App\Models\Partner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** N1 content: contact inbox, partner logos and the legal pages. */
class AdminContentTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_contact_messages_reach_the_admin_inbox(): void
    {
        Mail::fake();
        $this->postJson('/api/v1/contact', ['name' => 'Awa Test', 'email' => 'awa@example.com', 'subject' => 'Billets', 'message' => 'Bonjour, une question.'])
            ->assertCreated();
        Mail::assertQueued(ContactReceived::class, fn ($m) => $m->hasTo('admin@eventic.test') && $m->hasReplyTo('awa@example.com'));

        Sanctum::actingAs(User::where('email', 'admin@eventic.test')->first());
        $list = $this->getJson('/api/v1/admin/messages?status=unread')->assertOk()->json();
        $this->assertSame(1, $list['counts']['unread']);
        $id = $list['data'][0]['id'];
        $this->assertSame('Awa Test', $list['data'][0]['name']);

        $this->patchJson("/api/v1/admin/messages/$id", ['read' => true])->assertOk()->assertJsonPath('data.read', true)->assertJsonPath('unread', 0);
        $this->getJson('/api/v1/admin/messages?q=question')->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/admin/messages/$id")->assertOk();
        $this->assertSame(0, ContactMessage::count());
    }

    public function test_partners_and_legal_pages(): void
    {
        Storage::fake('public');
        Sanctum::actingAs(User::where('email', 'admin@eventic.test')->first());

        $this->post('/api/v1/admin/partners', ['name' => 'Alpha', 'url' => 'https://alpha.example', 'logo' => UploadedFile::fake()->image('a.png', 200, 80)], ['Accept' => 'application/json'])->assertCreated();
        $this->post('/api/v1/admin/partners', ['name' => 'Beta', 'logo' => UploadedFile::fake()->image('b.png', 200, 80)], ['Accept' => 'application/json'])->assertCreated();
        $this->post('/api/v1/admin/partners', ['name' => 'NoLogo'], ['Accept' => 'application/json'])->assertStatus(422);
        $beta = Partner::where('name', 'Beta')->first();
        Storage::disk('public')->assertExists($beta->logo_path);

        $this->postJson("/api/v1/admin/partners/{$beta->id}/move", ['direction' => 'up'])->assertOk()->assertJsonPath('data.0.name', 'Beta');
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('partners.0.name', 'Beta');

        $this->deleteJson("/api/v1/admin/partners/{$beta->id}")->assertOk()->assertJsonCount(1, 'data');
        Storage::disk('public')->assertMissing($beta->logo_path);

        // Legal page: not public until it has a text and is published.
        $this->getJson('/api/v1/pages/terms')->assertNotFound();
        $this->putJson('/api/v1/admin/pages/terms', ['title_fr' => 'CGU', 'is_published' => true])->assertStatus(422);
        $this->putJson('/api/v1/admin/pages/terms', ['title_fr' => 'CGU', 'title_en' => 'Terms', 'body_fr' => 'Texte FR', 'body_en' => 'Text EN', 'is_published' => true])
            ->assertOk()->assertJsonPath('data.is_published', true);
        $this->getJson('/api/v1/pages/terms', ['X-Locale' => 'fr'])->assertOk()->assertJsonPath('body', 'Texte FR');
        $this->getJson('/api/v1/pages/terms', ['X-Locale' => 'en'])->assertJsonPath('title', 'Terms');
        $this->putJson('/api/v1/admin/pages/about', ['title_fr' => 'x', 'is_published' => false])->assertNotFound();

        Sanctum::actingAs(User::where('email', 'organizer@eventic.test')->first());
        $this->getJson('/api/v1/admin/messages')->assertForbidden();
        $this->getJson('/api/v1/admin/partners')->assertForbidden();
    }
}
