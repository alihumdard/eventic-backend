<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\Testimonial;
use App\Payments\Providers\AirtelMoneyProvider;
use App\Payments\Providers\WaveProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * N1: platform settings. Commission rate, service fee and minimum payout; payment provider keys
 * (stored encrypted, never sent back); testimonials shown on the home page; the "how it works"
 * video. Money settings and keys ask for the admin's password again.
 */
class AdminSettingController extends Controller
{
    /** Fields each provider takes. secret: stored encrypted and never shown back. */
    private const PROVIDER_FIELDS = [
        'wave' => ['api_key' => true, 'webhook_secret' => true, 'base_url' => false, 'webhook_ips' => false],
        'airtel' => ['client_id' => false, 'client_secret' => true, 'webhook_secret' => true, 'base_url' => false, 'country' => false, 'webhook_ips' => false],
    ];

    public function show(): JsonResponse
    {
        return response()->json($this->data());
    }

    /** PUT /admin/settings/fees {commission_rate, service_fee, min_payout, current_password} */
    public function fees(Request $request): JsonResponse
    {
        $data = $request->validate([
            'commission_rate' => ['required', 'numeric', 'min:0', 'max:50'],
            'service_fee' => ['required', 'integer', 'min:0', 'max:10000'],
            'min_payout' => ['required', 'integer', 'min:500', 'max:10000000'],
            'current_password' => ['required', 'string'],
        ]);
        $this->checkPassword($request);

        $before = $this->data()['fees'];
        Setting::put('commission_rate', (string) round((float) $data['commission_rate'], 2));
        Setting::put('service_fee', (string) $data['service_fee']);
        Setting::put('min_payout', (string) $data['min_payout']);
        AuditLog::record('settings.fees', null, ['before' => $before, 'after' => array_diff_key($data, ['current_password' => 1])]);

        return response()->json([...$this->data(), 'message' => __('admin.settings.saved')]);
    }

    /**
     * PUT /admin/settings/providers/{key} {fields: {name: value}, clear: [names], current_password}.
     * An empty secret keeps the stored one; names in "clear" are removed.
     */
    public function provider(Request $request, string $key): JsonResponse
    {
        abort_unless(isset(self::PROVIDER_FIELDS[$key]), 404);
        $names = array_keys(self::PROVIDER_FIELDS[$key]);
        $data = $request->validate([
            'fields' => ['array'],
            'fields.*' => ['nullable', 'string', 'max:2000'],
            'fields.base_url' => ['nullable', 'url:https', 'max:255'],
            'clear' => ['array'],
            'clear.*' => [Rule::in($names)],
            'current_password' => ['required', 'string'],
        ]);
        $this->checkPassword($request);

        $changed = [];
        foreach (self::PROVIDER_FIELDS[$key] as $name => $secret) {
            $setting = "payments.$key.$name";
            if (in_array($name, $data['clear'] ?? [], true)) {
                Setting::where('key', $setting)->delete();
                $changed[] = "-$name";

                continue;
            }
            $value = trim((string) ($data['fields'][$name] ?? ''));
            if ($value === '' && $secret) {
                continue; // keep what is stored
            }
            if ($value === '') {
                if (Setting::where('key', $setting)->exists()) {
                    Setting::where('key', $setting)->delete();
                    $changed[] = "-$name";
                }

                continue;
            }
            Setting::put($setting, $value, $secret);
            $changed[] = $name;
        }
        \Illuminate\Support\Facades\Cache::forget('settings.all');
        AuditLog::record('settings.provider', null, ['provider' => $key, 'fields' => $changed]); // names only, never values

        return response()->json([...$this->data(), 'message' => __('admin.settings.provider_saved')]);
    }

    /** PUT /admin/settings/content {video_url} */
    public function content(Request $request): JsonResponse
    {
        $data = $request->validate(['video_url' => ['nullable', 'url', 'max:500']]);
        Setting::put('how_it_works.video_url', $data['video_url'] ?: null);
        AuditLog::record('settings.content', null, ['video_url' => $data['video_url'] ?? null]);

        return response()->json([...$this->data(), 'message' => __('admin.settings.saved')]);
    }

    // ---- Testimonials ------------------------------------------------------------------------------

    public function storeTestimonial(Request $request): JsonResponse
    {
        $t = Testimonial::create($this->testimonialInput($request) + ['sort_order' => (int) Testimonial::max('sort_order') + 1]);
        AuditLog::record('testimonial.created', $t);

        return response()->json([...$this->data(), 'message' => __('admin.settings.testimonial_saved')], 201);
    }

    public function updateTestimonial(Request $request, int $id): JsonResponse
    {
        $t = Testimonial::findOrFail($id);
        $t->update($this->testimonialInput($request, partial: true));
        AuditLog::record('testimonial.updated', $t, ['approved' => $t->is_approved]);

        return response()->json([...$this->data(), 'message' => __('admin.settings.testimonial_saved')]);
    }

    public function destroyTestimonial(int $id): JsonResponse
    {
        $t = Testimonial::findOrFail($id);
        if ($t->photo_path) {
            Storage::disk('public')->delete($t->photo_path);
        }
        $t->delete();
        AuditLog::record('testimonial.deleted', null, ['id' => $id, 'author' => $t->author_name]);

        return response()->json([...$this->data(), 'message' => __('admin.settings.testimonial_deleted')]);
    }

    /** POST /admin/testimonials/{id}/move {direction: up|down} */
    public function moveTestimonial(Request $request, int $id): JsonResponse
    {
        $dir = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        $list = Testimonial::orderBy('sort_order')->orderBy('id')->get()->values();
        $i = $list->search(fn ($t) => $t->id === $id);
        abort_if($i === false, 404);
        $j = $dir === 'up' ? $i - 1 : $i + 1;
        if ($j >= 0 && $j < $list->count()) {
            $items = $list->all();
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
            foreach ($items as $n => $t) {
                $t->update(['sort_order' => $n + 1]);
            }
        }

        return response()->json($this->data());
    }

    private function testimonialInput(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'author_name' => [$req, 'string', 'max:120'],
            'author_role' => ['sometimes', 'nullable', 'string', 'max:120'],
            'author_role_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'quote_fr' => [$req, 'string', 'max:600'],
            'quote_en' => ['sometimes', 'nullable', 'string', 'max:600'],
            'rating' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'is_approved' => ['sometimes', 'boolean'],
        ]);

        return $data;
    }

    // ---- Helpers -------------------------------------------------------------------------------------

    private function checkPassword(Request $request): void
    {
        if (! Hash::check((string) $request->input('current_password'), $request->user()->password)) {
            throw ValidationException::withMessages(['current_password' => __('admin.settings.bad_password')]);
        }
    }

    private function data(): array
    {
        $real = ['wave' => new WaveProvider, 'airtel' => new AirtelMoneyProvider];
        $providers = [];
        foreach (['wave', 'airtel', 'nita', 'amana'] as $key) {
            $fields = [];
            foreach (self::PROVIDER_FIELDS[$key] ?? [] as $name => $secret) {
                $stored = Setting::get("payments.$key.$name");
                $env = config("eventic.providers.$key.$name");
                $fields[] = [
                    'name' => $name,
                    'secret' => $secret,
                    'source' => $stored !== null && $stored !== '' ? 'settings' : ($env !== null && $env !== '' ? 'env' : null),
                    // Secrets are never sent back, only whether one is set.
                    'value' => $secret ? null : ($stored ?? $env),
                    'hint' => $secret && ($stored ?: $env) ? '••••'.substr((string) ($stored ?: $env), -4) : null,
                ];
            }
            $providers[] = [
                'key' => $key,
                'connectable' => isset(self::PROVIDER_FIELDS[$key]),
                'configured' => isset($real[$key]) ? $real[$key]->isConfigured() : false,
                'fields' => $fields,
                'webhook_url' => rtrim((string) config('app.url'), '/')."/api/v1/webhooks/$key",
            ];
        }

        return [
            'fees' => [
                'commission_rate' => (float) Setting::get('commission_rate', config('eventic.commission_rate')),
                'service_fee' => (int) Setting::get('service_fee', config('eventic.service_fee')),
                'min_payout' => (int) Setting::get('min_payout', config('eventic.min_payout')),
            ],
            'sandbox' => (bool) config('eventic.payments_sandbox'),
            'providers' => $providers,
            'content' => ['video_url' => Setting::get('how_it_works.video_url')],
            'testimonials' => Testimonial::orderBy('sort_order')->orderBy('id')->get()->map(fn (Testimonial $t) => [
                'id' => $t->id,
                'author_name' => $t->author_name,
                'author_role' => $t->author_role,
                'author_role_en' => $t->author_role_en,
                'quote_fr' => $t->quote_fr,
                'quote_en' => $t->quote_en,
                'rating' => (int) $t->rating,
                'is_approved' => $t->is_approved,
                'photo_url' => $t->photo_path ? Storage::disk('public')->url($t->photo_path) : null,
            ])->values(),
        ];
    }
}
