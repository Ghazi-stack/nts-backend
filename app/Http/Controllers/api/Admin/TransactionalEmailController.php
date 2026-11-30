<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\TransactionalEmailTemplateResource;
use App\Mail\TransactionalTemplatedMail;
use App\Models\TransactionalEmailTemplate;
use App\Models\TransactionalEmailPhrase;
use App\Models\Logo;
use App\Services\TransactionalEmailContext;
use App\Services\TransactionalEmailService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class TransactionalEmailController extends Controller
{
    public function __construct(private TransactionalEmailService $svc) {}

    public function index(Request $r)
    {
        try {
            $q = TransactionalEmailTemplate::with([
                'updater',
                'phrases' => function ($q) {
                    $q->orderBy('is_system', 'desc')->orderBy('id', 'asc');
                }
            ])
                ->ofStore(current_store_id());

            if ($r->filled('search')) {
                $s = $r->search;
                $q->where(fn($qq) => $qq->where('name', 'like', "%$s%")
                    ->orWhere('key', 'like', "%$s%"));
            }

            $q->orderBy('id');

            $pageSize = (int) $r->input('pageSize', 50);
            $rows = $q->paginate($pageSize);

            return response()->json([
                'status'  => true,
                'message' => 'Email templates fetched.',
                'data'    => TransactionalEmailTemplateResource::collection($rows),
                'pagination' => [
                    'total'    => $rows->total(),
                    'page'     => $rows->currentPage(),
                    'pageSize' => $rows->perPage(),
                    'lastPage' => $rows->lastPage(),
                ]
            ]);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function show(string $key)
    {
        $tpl = TransactionalEmailTemplate::with([
            'updater',
            'phrases' => function ($q) {
                $q->orderBy('is_system', 'desc')->orderBy('id', 'asc');
            }
        ])
            ->ofStore(current_store_id())
            ->key($key)
            ->firstOrFail();

        return response()->json([
            'status'  => true,
            'message' => 'Template fetched.',
            'data'    => new TransactionalEmailTemplateResource($tpl)
        ]);
    }

    public function upsert(Request $r, string $key)
    {
        try {
            $data = $r->validate([
                'name'        => 'nullable|string|max:255',
                'description' => 'nullable|string',
                'enabled'     => 'nullable|boolean',
                'from_name'   => 'nullable|string|max:255',
                'from_email'  => 'nullable|email',
                'reply_to'    => 'nullable|email',
                'cc'          => 'nullable|string',
                'bcc'         => 'nullable|string',
                'subject'     => 'nullable|string|max:255',
                'body_html'   => 'nullable|string',
                'body_text'   => 'nullable|string',
                'variables'   => 'nullable|array',
                'locale'      => 'nullable|string|max:12',
            ]);

            // Password Reset and Sign-in Link Request always stay enabled.
            if (!TransactionalEmailService::canDisable($key)) {
                $data['enabled'] = true;
            }

            $tpl = TransactionalEmailTemplate::updateOrCreate(
                ['store_id' => current_store_id(), 'key' => $key],
                array_merge(
                    ['name' => $data['name'] ?? ucwords(str_replace('_', ' ', $key))],
                    $data,
                    ['updated_by' => auth()->id()]
                )
            )->load(['updater', 'phrases']);

            return response()->json([
                'status'  => true,
                'message' => 'Template saved.',
                'data'    => new TransactionalEmailTemplateResource($tpl)
            ], 201);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function toggle(string $key)
    {
        $tpl = TransactionalEmailTemplate::ofStore(current_store_id())->key($key)->firstOrFail();

        // Password Reset and Sign-in Link Request cannot be disabled
        // (a row disabled earlier can still be switched back on).
        if (!TransactionalEmailService::canDisable($key) && $tpl->enabled) {
            return response()->json([
                'status'  => false,
                'message' => 'This email cannot be disabled. Customers need it to reset their password or sign in.',
            ], 422);
        }

        $tpl->update([
            'enabled'    => !$tpl->enabled,
            'updated_by' => auth()->id()
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Status updated.',
            'data'    => new TransactionalEmailTemplateResource($tpl->fresh(['updater', 'phrases']))
        ]);
    }

    public function preview(Request $r, string $key)
    {
        $tpl = $this->svc->get(current_store_id(), $key);

        // Sample order/customer data for this template, plus the real store
        // (name, URL, logo). Values sent in "data" override the sample.
        $render = $this->svc->render($tpl, $this->sampleData($key, $r->input('data', [])));

        return response()->json([
            'status'  => true,
            'message' => 'Preview generated.',
            'data'    => $render
        ]);
    }
    public function sendTest(Request $r, string $key)
    {
        $storeId = current_store_id();

        if (!$storeId) {
            return response()->json(['error' => 'Store not selected.'], 400);
        }

        $tpl = $this->svc->get($storeId, $key);

        // Test emails only for enabled templates (Password Reset and
        // Sign-in Link Request always count as enabled).
        if (!$tpl->enabled && TransactionalEmailService::canDisable($key)) {
            return response()->json([
                'status'  => false,
                'message' => 'Template is disabled. Enable it to send a test email.',
                'error'   => 'Template is disabled.',
            ], 400);
        }

        $r->validate([
            'to'   => 'required|email',
            'data' => 'nullable|array',
        ]);

        $render  = $this->svc->render($tpl, $this->sampleData($key, $r->input('data', [])));
        $headers = $this->svc->headers($tpl);

        Mail::to($r->to)->send(
            new TransactionalTemplatedMail(
                $render['subject'],
                $render['html'],
                $render['text'],
                $headers,
                storeId: (int) $storeId
            )
        );

        return response()->json(['status' => true, 'message' => 'Test email sent.']);
    }

    // ==================== PHRASES ====================

    public function addPhrase(Request $r, string $key)
    {
        $r->validate([
            'phraseName'  => 'required|string',
            'phraseValue' => 'nullable|string',
        ]);

        $tpl = TransactionalEmailTemplate::ofStore(current_store_id())->key($key)->firstOrFail();

        $phrase = TransactionalEmailPhrase::create([
            'template_id'  => $tpl->id,
            'phrase_name'  => $r->phraseName,
            'phrase_value' => $r->phraseValue ?? '',
            'is_system'    => false,
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Phrase added.',
            'data'    => [
                'id'          => $phrase->id,
                'phraseName'  => $phrase->phrase_name,
                'phraseValue' => $phrase->phrase_value,
                'isSystem'    => $phrase->is_system,
            ]
        ], 201);
    }

    public function updatePhrases(Request $r, string $key)
    {
        $r->validate([
            'phrases'               => 'required|array',
            'phrases.*.id'          => 'nullable|integer',
            'phrases.*.phraseName'  => 'required|string',
            'phrases.*.phraseValue' => 'nullable|string',
        ]);

        $tpl = TransactionalEmailTemplate::ofStore(current_store_id())->key($key)->firstOrFail();

        $duplicates = [];

        foreach ($r->phrases as $p) {
            if (!empty($p['id'])) {
                // ID hai - update karo
                TransactionalEmailPhrase::where('id', $p['id'])
                    ->where('template_id', $tpl->id)
                    ->update([
                        'phrase_name'  => $p['phraseName'],
                        'phrase_value' => $p['phraseValue'] ?? '',
                    ]);
            } else {
                // ID nahi - check duplicate
                $exists = TransactionalEmailPhrase::where('template_id', $tpl->id)
                    ->where('phrase_name', $p['phraseName'])
                    ->exists();

                if ($exists) {
                    $duplicates[] = $p['phraseName'];
                } else {
                    TransactionalEmailPhrase::create([
                        'template_id'  => $tpl->id,
                        'phrase_name'  => $p['phraseName'],
                        'phrase_value' => $p['phraseValue'] ?? '',
                        'is_system'    => false,
                    ]);
                }
            }
        }

        $tpl->update(['updated_by' => auth()->id()]);

        // Response
        if (!empty($duplicates)) {
            return response()->json([
                'status'  => false,
                'message' => 'Duplicate phrase name: ' . implode(', ', $duplicates),
                'duplicates' => $duplicates,
            ], 422);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Phrases updated.',
        ]);
    }

    public function deletePhrase(string $key, int $phraseId)
    {
        $tpl = TransactionalEmailTemplate::ofStore(current_store_id())->key($key)->first();

        if (!$tpl) {
            return response()->json([
                'status'  => false,
                'message' => 'Template not found.',
            ], 404);
        }

        $phrase = TransactionalEmailPhrase::where('template_id', $tpl->id)
            ->where('id', $phraseId)
            ->first();

        if (!$phrase) {
            return response()->json([
                'status'  => false,
                'message' => 'Phrase not found.',
            ], 404);
        }

        $phrase->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Phrase deleted successfully.',
        ]);
    }

    public function updateCode(Request $r, string $key)
    {
        $r->validate([
            'bodyHtml' => 'required|string',
        ]);

        $tpl = TransactionalEmailTemplate::ofStore(current_store_id())->key($key)->firstOrFail();

        $tpl->update([
            'body_html'  => $r->bodyHtml,
            'updated_by' => auth()->id(),
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Code updated successfully.',
        ]);
    }

    public function resetToDefault(string $key)
    {
        $storeId = current_store_id();

        $tpl = TransactionalEmailTemplate::ofStore($storeId)->key($key)->first();

        if (!$tpl) {
            return response()->json([
                'status'  => false,
                'message' => 'Template not found.',
            ], 404);
        }

        // System phrases reset to original seeder values
        $defaultPhrases = $this->getDefaultPhrases($key);

        // Custom phrases delete, plus system phrases the default template
        // no longer has (left over from the pre-v2 templates).
        TransactionalEmailPhrase::where('template_id', $tpl->id)
            ->where(function ($q) use ($defaultPhrases) {
                $q->where('is_system', false)
                    ->orWhereNotIn('phrase_name', array_column($defaultPhrases, 'phrase_name'));
            })
            ->delete();
        foreach ($defaultPhrases as $phrase) {
            TransactionalEmailPhrase::updateOrCreate(
                ['template_id' => $tpl->id, 'phrase_name' => $phrase['phrase_name']],
                ['phrase_value' => $phrase['phrase_value'], 'is_system' => true]
            );
        }

        // HTML (and subject) reset to the current default template
        $tpl->update(array_filter([
            'body_html'  => $this->getDefaultHtml($key),
            'subject'    => $this->getDefaultSubject($key),
            'updated_by' => auth()->id(),
        ], fn($v) => $v !== null));

        return response()->json([
            'status'  => true,
            'message' => 'Reset successful.',
        ]);
    }

    /**
     * Variables a template can use, for the dashboard code editor.
     */
    public function variables(string $key)
    {
        $tpl = TransactionalEmailTemplate::ofStore(current_store_id())->key($key)->firstOrFail();

        $variables = collect(TransactionalEmailContext::variables($key))
            ->map(fn($description, $name) => ['name' => $name, 'description' => $description])
            ->values();

        return response()->json([
            'status'  => true,
            'message' => 'Template variables fetched.',
            'data'    => [
                'key'           => $tpl->key,
                'isLive'        => TransactionalEmailService::isLiveTemplate($tpl->body_html),
                'sendsEmail'    => in_array($key, TransactionalEmailContext::SENDING_KEYS, true),
                'variables'     => $variables,
            ],
        ]);
    }

    /**
     * Sample data + the real store (name, URL, logo) for preview/test sends.
     */
    private function sampleData(string $key, $override): array
    {
        $store = current_store_registry();
        $logoUrl = Logo::where('store_id', current_store_id())->value('logo_url');

        $data = TransactionalEmailContext::withLegacyAliases(
            TransactionalEmailContext::sample($key, $store, $logoUrl)
        );

        return is_array($override) ? TransactionalEmailContext::mergeOverrides($data, $override) : $data;
    }

    private function getDefaultSubject(string $key): ?string
    {
        foreach ($this->defaultTemplates() as $item) {
            if ($item['key'] === $key) {
                return $item['subject'] ?? null;
            }
        }

        return null;
    }

    private function defaultTemplates(): array
    {
        $seeder = new \Database\Seeders\TransactionalEmailTemplateSeeder();
        $method = (new \ReflectionClass($seeder))->getMethod('getTemplates');
        $method->setAccessible(true);

        return $method->invoke($seeder);
    }

    private function getDefaultHtml(string $key): string
    {
        $seeder = new \Database\Seeders\TransactionalEmailTemplateSeeder();
        $method = (new \ReflectionClass($seeder))->getMethod('getTemplates');
        $method->setAccessible(true);
        $all = $method->invoke($seeder);

        foreach ($all as $item) {
            if ($item['key'] === $key) {
                return $item['body_html'];
            }
        }
        return '';
    }

    private function getDefaultPhrases(string $key): array
    {
        $seeder = new \Database\Seeders\TransactionalEmailTemplateSeeder();
        $method = (new \ReflectionClass($seeder))->getMethod('getTemplates');
        $method->setAccessible(true);
        $all = $method->invoke($seeder);

        foreach ($all as $item) {
            if ($item['key'] === $key) {
                return $item['phrases'] ?? [];
            }
        }
        return [];
    }
}
