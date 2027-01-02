<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use App\Models\Page;
use App\Models\Partner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Section 6 "Content", N1 settings: the super admin reads the contact form messages, manages the
 * partner logos of the home page, and writes the legal pages the sign-up form asks people to accept
 * (terms of use, privacy policy). The texts are the client's: nothing is pre-filled.
 */
class AdminContentController extends Controller
{
    /** Pages edited here. The about and organizers pages are designed pages with their own texts. */
    public const PAGES = ['terms', 'privacy'];

    // ---- Contact messages --------------------------------------------------

    public function messages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['unread', 'read'])],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = ContactMessage::query()
            ->when(($data['status'] ?? null) === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when(($data['status'] ?? null) === 'read', fn ($q) => $q->whereNotNull('read_at'))
            ->when($data['q'] ?? null, fn ($q, $t) => $q->where(fn ($q) => $q->where('name', 'like', "%$t%")->orWhere('email', 'like', "%$t%")
                ->orWhere('subject', 'like', "%$t%")->orWhere('message', 'like', "%$t%")))
            ->latest('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (ContactMessage $m) => $this->message($m))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            'counts' => ['all' => ContactMessage::count(), 'unread' => ContactMessage::whereNull('read_at')->count(), 'read' => ContactMessage::whereNotNull('read_at')->count()],
        ]);
    }

    /** PATCH /admin/messages/{id} {read: bool} */
    public function markMessage(Request $request, int $id): JsonResponse
    {
        $read = $request->validate(['read' => ['required', 'boolean']])['read'];
        $m = ContactMessage::findOrFail($id);
        $m->update(['read_at' => $read ? ($m->read_at ?? now()) : null]);

        return response()->json(['data' => $this->message($m), 'unread' => ContactMessage::whereNull('read_at')->count()]);
    }

    public function destroyMessage(int $id): JsonResponse
    {
        $m = ContactMessage::findOrFail($id);
        AuditLog::record('contact.deleted', $m, ['email' => $m->email]);
        $m->delete();

        return response()->json(['unread' => ContactMessage::whereNull('read_at')->count()]);
    }

    private function message(ContactMessage $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name,
            'email' => $m->email,
            'phone' => $m->phone,
            'subject' => $m->subject,
            'message' => $m->message,
            'read' => $m->read_at !== null,
            'created_at' => $m->created_at->toIso8601String(),
        ];
    }

    // ---- Partners ----------------------------------------------------------

    public function partners(): JsonResponse
    {
        return response()->json(['data' => $this->partnerList()]);
    }

    /** POST /admin/partners (multipart) {name, url?, logo} */
    public function storePartner(Request $request): JsonResponse
    {
        $data = $this->partnerInput($request, true);
        $partner = Partner::create([
            'name' => $data['name'],
            'url' => $data['url'] ?? null,
            'logo_path' => $request->file('logo')->store('partners', 'public'),
            'sort_order' => (int) Partner::max('sort_order') + 1,
        ]);
        AuditLog::record('partner.created', $partner, ['name' => $partner->name]);

        return response()->json(['data' => $this->partnerList(), 'message' => __('admin.content.partner_saved')], 201);
    }

    /** POST /admin/partners/{id} (multipart, so a new logo can come along) {name, url?, logo?} */
    public function updatePartner(Request $request, int $id): JsonResponse
    {
        $partner = Partner::findOrFail($id);
        $data = $this->partnerInput($request, false);
        $changes = ['name' => $data['name'], 'url' => $data['url'] ?? null];
        if ($request->hasFile('logo')) {
            Storage::disk('public')->delete($partner->logo_path);
            $changes['logo_path'] = $request->file('logo')->store('partners', 'public');
        }
        $partner->update($changes);

        return response()->json(['data' => $this->partnerList(), 'message' => __('admin.content.partner_saved')]);
    }

    public function destroyPartner(int $id): JsonResponse
    {
        $partner = Partner::findOrFail($id);
        Storage::disk('public')->delete($partner->logo_path);
        AuditLog::record('partner.deleted', $partner, ['name' => $partner->name]);
        $partner->delete();

        return response()->json(['data' => $this->partnerList(), 'message' => __('admin.content.partner_deleted')]);
    }

    /** POST /admin/partners/{id}/move {direction: up|down} */
    public function movePartner(Request $request, int $id): JsonResponse
    {
        $dir = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        $items = Partner::orderBy('sort_order')->orderBy('id')->get()->values()->all();
        $i = collect($items)->search(fn ($p) => $p->id === $id);
        abort_if($i === false, 404);
        $j = $dir === 'up' ? $i - 1 : $i + 1;
        if ($j >= 0 && $j < count($items)) {
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
            foreach ($items as $n => $p) {
                $p->update(['sort_order' => $n + 1]);
            }
        }

        return response()->json(['data' => $this->partnerList()]);
    }

    private function partnerInput(Request $request, bool $new): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'url' => ['nullable', 'url:http,https', 'max:255'],
            'logo' => [$new ? 'required' : 'nullable', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:1024'],
        ]);
    }

    private function partnerList(): array
    {
        return Partner::orderBy('sort_order')->orderBy('id')->get()->map(fn (Partner $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'url' => $p->url,
            'logo_url' => Storage::disk('public')->url($p->logo_path),
        ])->values()->all();
    }

    // ---- Legal pages -------------------------------------------------------

    public function pages(): JsonResponse
    {
        return response()->json(['data' => collect(self::PAGES)->map(fn ($slug) => $this->pageData($slug))->values()]);
    }

    /** PUT /admin/pages/{slug} {title_fr, title_en?, body_fr?, body_en?, is_published} */
    public function updatePage(Request $request, string $slug): JsonResponse
    {
        abort_unless(in_array($slug, self::PAGES, true), 404);
        $data = $request->validate([
            'title_fr' => ['required', 'string', 'max:150'],
            'title_en' => ['nullable', 'string', 'max:150'],
            'body_fr' => ['nullable', 'string', 'max:100000', Rule::requiredIf(fn () => $request->boolean('is_published'))],
            'body_en' => ['nullable', 'string', 'max:100000'],
            'is_published' => ['required', 'boolean'],
        ]);
        $page = Page::updateOrCreate(['slug' => $slug], $data);
        AuditLog::record('page.updated', $page, ['slug' => $slug, 'published' => $page->is_published]);

        return response()->json(['data' => $this->pageData($slug), 'message' => __('admin.content.page_saved')]);
    }

    private function pageData(string $slug): array
    {
        $p = Page::where('slug', $slug)->first();

        return [
            'slug' => $slug,
            'title_fr' => $p?->title_fr ?? '',
            'title_en' => $p?->title_en ?? '',
            'body_fr' => $p?->body_fr ?? '',
            'body_en' => $p?->body_en ?? '',
            'is_published' => (bool) ($p?->is_published && $p?->body_fr),
            'updated_at' => $p?->updated_at?->toIso8601String(),
        ];
    }
}
