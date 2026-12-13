<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Mail\TransactionalTemplatedMail;
use App\Models\AbandonedCartEmailPhrase;
use App\Models\AbandonedCartEmailTemplate;
use App\Models\CouponCode;
use App\Services\AbandonedCart\AbandonedCartDefaultTemplate;
use App\Services\AbandonedCart\AbandonedCartEmailContext;
use App\Services\AbandonedCart\AbandonedCartEmailService;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Dashboard > Marketing > Abandoned cart emails (BigCommerce's "Abandoned
 * cart saver emails"): the store switch, the template list (Send in, Coupon
 * code, Emails sent, Status), and each template's settings, phrases, code,
 * preview and test email.
 *
 * Every store has one storefront, so the "Global (storefront defaults)"
 * dropdown and the storefront share the same templates.
 */
class AbandonedCartEmailController extends Controller
{
    public function __construct(private AbandonedCartEmailService $service) {}

    /** GET /abandoned-cart-emails: switch + templates. */
    public function index(): JsonResponse
    {
        $storeId = $this->storeId();
        $setting = $this->service->settings($storeId);

        $templates = $this->service->sortBySendIn(
            AbandonedCartEmailTemplate::with('coupon')->ofStore($storeId)->get()
        );
        $counts = $this->service->sentCounts($storeId, $templates->pluck('id')->all());
        $storeName = AbandonedCartEmailContext::store($storeId)['name'];

        return response()->json([
            'status'  => true,
            'message' => 'Abandoned cart emails fetched.',
            'data'    => [
                'enabled'             => (bool) $setting->enabled,
                'scope'               => 'global',
                'scopes'              => [
                    ['id' => 'global', 'name' => 'Global (storefront defaults)'],
                    ['id' => 'storefront', 'name' => $storeName],
                ],
                'maxEnabledTemplates' => AbandonedCartEmailService::MAX_ENABLED,
                'enabledCount'        => $templates->where('enabled', true)->count(),
                'templates'           => $templates
                    ->map(fn ($t) => $this->service->payload($t, $counts[$t->id] ?? 0, false))
                    ->all(),
            ],
        ]);
    }

    /** PUT /abandoned-cart-emails/settings: "Send abandoned cart saver emails". */
    public function updateSettings(Request $request): JsonResponse
    {
        $validator = Validator::make(ApiCase::camelInput($request->all()), [
            'enabled' => 'required|boolean',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        $setting = $this->service->settings($this->storeId());
        $setting->update(['enabled' => (bool) $validator->validated()['enabled']]);

        return response()->json([
            'status'  => true,
            'message' => $setting->enabled ? 'Abandoned cart emails enabled.' : 'Abandoned cart emails disabled.',
            'data'    => ['enabled' => (bool) $setting->enabled],
        ]);
    }

    /** GET /abandoned-cart-emails/variables: values the Code tab can use. */
    public function variables(): JsonResponse
    {
        return response()->json([
            'status'  => true,
            'message' => 'Template variables fetched.',
            'data'    => [
                'variables' => collect(AbandonedCartEmailContext::variables())
                    ->map(fn ($description, $name) => ['name' => $name, 'description' => $description])
                    ->values()
                    ->all(),
                'defaultPhrases' => collect(AbandonedCartDefaultTemplate::phrases())
                    ->map(fn ($value, $name) => ['phraseName' => $name, 'phraseValue' => $value])
                    ->values()
                    ->all(),
                // The built-in subject and code, so "Add template" opens
                // with them filled in, as in BigCommerce.
                'defaultSubject'  => AbandonedCartDefaultTemplate::SUBJECT,
                'defaultBodyHtml' => AbandonedCartDefaultTemplate::html(),
            ],
        ]);
    }

    /** GET /abandoned-cart-emails/coupons: "Browse Coupon Codes". */
    public function coupons(Request $request): JsonResponse
    {
        $storeId = $this->storeId();
        $pageSize = max(1, min(100, (int) $request->input('pageSize', 10)));
        $search = trim((string) $request->input('search', ''));

        $rows = CouponCode::where('store_id', $storeId)
            ->when($search !== '', fn ($q) => $q->where(fn ($qq) => $qq
                ->where('couponName', 'like', '%' . $search . '%')
                ->orWhere('couponCode', 'like', '%' . $search . '%')))
            ->orderBy('id', 'desc')
            ->paginate($pageSize);

        return response()->json([
            'status'  => true,
            'message' => 'Coupons fetched.',
            'data'    => collect($rows->items())->map(fn ($c) => $this->service->couponPayload($c))->all(),
            'pagination' => [
                'total'    => $rows->total(),
                'page'     => $rows->currentPage(),
                'pageSize' => $rows->perPage(),
                'lastPage' => $rows->lastPage(),
            ],
        ]);
    }

    /** GET /abandoned-cart-emails/templates/{id} */
    public function show(int $id): JsonResponse
    {
        $template = $this->findTemplate($id);
        if (!$template) {
            return $this->notFound();
        }

        return $this->templateResponse($template, 'Template fetched.');
    }

    /** POST /abandoned-cart-emails/templates: "Add template". */
    public function store(Request $request): JsonResponse
    {
        $storeId = $this->storeId();
        $this->service->settings($storeId);

        $input = ApiCase::camelInput($request->all());
        [$data, $errors] = $this->validateTemplate($input, null);
        if ($errors) {
            return $this->validationError($errors);
        }

        $enable = (bool) ($data['enabled'] ?? false);
        $hours = $this->hours($data['sendInValue'], $data['sendInUnit']);

        return DB::connection('tenant')->transaction(function () use ($storeId, $data, $enable, $hours) {
            $this->lockTemplates($storeId);

            if ($enable && ($error = $this->service->enableError($storeId, $hours))) {
                return $this->validationError(['enabled' => [$error]]);
            }

            $phrases = $this->service->phraseMapFromInput($data['phrases'] ?? null);

            $template = $this->service->createTemplate($storeId, array_filter([
                'send_in_value'  => $data['sendInValue'],
                'send_in_unit'   => $data['sendInUnit'],
                'coupon_code_id' => $data['couponCodeId'] ?? null,
                'enabled'        => $enable,
                'subject'        => $data['subject'] ?? null,
                'body_html'      => $data['bodyHtml'] ?? null,
            ], fn ($v) => $v !== null), $phrases === null ? null : $phrases + AbandonedCartDefaultTemplate::phrases(), auth()->id());

            return $this->templateResponse($template, 'Template created.', 201);
        });
    }

    /**
     * PUT /abandoned-cart-emails/templates/{id}: the edit page's Save
     * (Send in, coupon, enabled, subject, code and phrases in one request;
     * fields that are not sent are kept).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $storeId = $this->storeId();
        $input = ApiCase::camelInput($request->all());

        return DB::connection('tenant')->transaction(function () use ($storeId, $id, $input) {
            $this->lockTemplates($storeId);

            $template = $this->findTemplate($id);
            if (!$template) {
                return $this->notFound();
            }

            [$data, $errors] = $this->validateTemplate($input, $template);
            if ($errors) {
                return $this->validationError($errors);
            }

            $value = $data['sendInValue'] ?? $template->send_in_value;
            $unit = $data['sendInUnit'] ?? $template->send_in_unit;
            $enable = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : (bool) $template->enabled;

            if ($enable && ($error = $this->service->enableError($storeId, $this->hours($value, $unit), $template->id))) {
                return $this->validationError(['enabled' => [$error]]);
            }

            $phraseErrors = $this->savePhrases($template, $data['phrases'] ?? null);
            if ($phraseErrors) {
                return $this->validationError($phraseErrors);
            }

            $updates = ApiCase::toColumns($data, [
                'sendInValue'  => 'send_in_value',
                'sendInUnit'   => 'send_in_unit',
                'couponCodeId' => 'coupon_code_id',
                'subject'      => 'subject',
                'bodyHtml'     => 'body_html',
            ]);
            $updates['enabled'] = $enable;
            $updates['updated_by'] = auth()->id();

            $template->update($updates);

            return $this->templateResponse($template->fresh(), 'Template saved.');
        });
    }

    /** DELETE /abandoned-cart-emails/templates/{id} */
    public function destroy(int $id): JsonResponse
    {
        $template = $this->findTemplate($id);
        if (!$template) {
            return $this->notFound();
        }

        $template->delete();

        return response()->json(['status' => true, 'message' => 'Template deleted.']);
    }

    /** POST /abandoned-cart-emails/templates/{id}/duplicate: the copy is disabled. */
    public function duplicate(int $id): JsonResponse
    {
        $template = $this->findTemplate($id);
        if (!$template) {
            return $this->notFound();
        }

        $copy = $this->service->duplicate($template->load('phrases'), auth()->id());

        return $this->templateResponse($copy, 'Template duplicated.', 201);
    }

    /** PATCH /abandoned-cart-emails/templates/{id}/status: Enable / Disable. */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make(ApiCase::camelInput($request->all()), [
            'enabled' => 'required|boolean',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }
        $enable = (bool) $validator->validated()['enabled'];
        $storeId = $this->storeId();

        return DB::connection('tenant')->transaction(function () use ($storeId, $id, $enable) {
            $this->lockTemplates($storeId);

            $template = $this->findTemplate($id);
            if (!$template) {
                return $this->notFound();
            }

            if ($enable && !$template->enabled
                && ($error = $this->service->enableError($storeId, $template->sendInHours(), $template->id))) {
                return $this->validationError(['enabled' => [$error]]);
            }

            $template->update(['enabled' => $enable, 'updated_by' => auth()->id()]);

            return $this->templateResponse($template->fresh(), $enable ? 'Template enabled.' : 'Template disabled.');
        });
    }

    /** DELETE /abandoned-cart-emails/templates/{id}/phrases/{phraseId} */
    public function deletePhrase(int $id, int $phraseId): JsonResponse
    {
        $template = $this->findTemplate($id);
        if (!$template) {
            return $this->notFound();
        }

        $deleted = AbandonedCartEmailPhrase::where('template_id', $template->id)->where('id', $phraseId)->delete();
        if (!$deleted) {
            return response()->json(['status' => false, 'message' => 'Phrase not found.'], 404);
        }

        return response()->json(['status' => true, 'message' => 'Phrase deleted.']);
    }

    /** POST /abandoned-cart-emails/templates/{id}/reset: built-in subject, code and phrases. */
    public function reset(int $id): JsonResponse
    {
        $template = $this->findTemplate($id);
        if (!$template) {
            return $this->notFound();
        }

        $this->service->resetToDefault($template, auth()->id());

        return $this->templateResponse($template->fresh(), 'Template restored to default.');
    }

    /**
     * POST /abandoned-cart-emails/preview and /templates/{id}/preview.
     * Unsaved subject, bodyHtml, phrases and couponCodeId from the editor
     * override the saved template; without an id the built-in default is
     * the base (for "Add template").
     */
    public function preview(Request $request, ?int $id = null): JsonResponse
    {
        [$rendered, $error] = $this->renderForEditor($request, $id);
        if ($error) {
            return $error;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Preview generated.',
            'data'    => $rendered,
        ]);
    }

    /** POST /abandoned-cart-emails/send-test and /templates/{id}/send-test: {to, ...editor overrides}. */
    public function sendTest(Request $request, ?int $id = null): JsonResponse
    {
        $validator = Validator::make(ApiCase::camelInput($request->all()), [
            'to' => 'required|email:rfc|max:255',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        [$rendered, $error] = $this->renderForEditor($request, $id);
        if ($error) {
            return $error;
        }

        Mail::to($validator->validated()['to'])->send(new TransactionalTemplatedMail(
            $rendered['subject'],
            $rendered['html'],
            $rendered['text'],
            [],
            storeId: $this->storeId()
        ));

        return response()->json(['status' => true, 'message' => 'Test email sent.']);
    }

    // ------------------------------------------------------------ helpers

    private function storeId(): int
    {
        return (int) current_store_id();
    }

    private function findTemplate(int $id): ?AbandonedCartEmailTemplate
    {
        return AbandonedCartEmailTemplate::with(['phrases', 'coupon'])
            ->ofStore($this->storeId())
            ->find($id);
    }

    /** Serializes enable checks of one store (at most three enabled). */
    private function lockTemplates(int $storeId): void
    {
        DB::connection('tenant')->table('abandoned_cart_email_settings')
            ->where('store_id', $storeId)
            ->lockForUpdate()
            ->first();
    }

    private function hours($value, $unit): int
    {
        return (int) $value * ($unit === AbandonedCartEmailTemplate::UNIT_DAY ? 24 : 1);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, array<int, string>>|null}
     */
    private function validateTemplate(array $input, ?AbandonedCartEmailTemplate $template): array
    {
        $creating = $template === null;
        $storeId = $this->storeId();

        $validator = Validator::make($input, [
            'sendInValue'           => [$creating ? 'required' : 'sometimes', 'integer', 'min:1'],
            'sendInUnit'            => [$creating ? 'required' : 'sometimes', Rule::in([AbandonedCartEmailTemplate::UNIT_HOUR, AbandonedCartEmailTemplate::UNIT_DAY])],
            'couponCodeId'          => ['sometimes', 'nullable', 'integer'],
            'couponCode'            => ['sometimes', 'nullable', 'string', 'max:191'],
            'enabled'               => ['sometimes', 'boolean'],
            'subject'               => ['sometimes', 'nullable', 'string', 'max:255'],
            'bodyHtml'              => ['sometimes', 'nullable', 'string', 'max:1000000'],
            'phrases'               => ['sometimes', 'nullable', 'array'],
            'phrases.*.id'          => ['nullable', 'integer'],
            'phrases.*.phraseName'  => ['required', 'string', 'max:100', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/'],
            'phrases.*.phraseValue' => ['nullable', 'string', 'max:65000'],
        ], [
            'phrases.*.phraseName.regex' => 'A phrase name starts with a letter and contains only letters, numbers and underscores.',
        ]);

        if ($validator->fails()) {
            return [[], $validator->errors()->toArray()];
        }

        $data = $validator->validated();
        $errors = [];

        $value = $data['sendInValue'] ?? $template?->send_in_value;
        $unit = $data['sendInUnit'] ?? $template?->send_in_unit;
        $max = $unit === AbandonedCartEmailTemplate::UNIT_DAY ? AbandonedCartEmailService::MAX_DAYS : AbandonedCartEmailService::MAX_HOURS;
        if ((int) $value > $max) {
            $errors['sendInValue'][] = 'Send in must be between 1 and ' . $max . ' ' . $unit . 's.';
        }

        // Coupon by id ("Browse Coupon Codes") or by code (typed in).
        if (array_key_exists('couponCode', $data) && !array_key_exists('couponCodeId', $data)) {
            $code = trim((string) $data['couponCode']);
            if ($code === '') {
                $data['couponCodeId'] = null;
            } else {
                $data['couponCodeId'] = CouponCode::where('store_id', $storeId)->where('couponCode', $code)->value('id');
                if (!$data['couponCodeId']) {
                    $errors['couponCode'][] = 'No coupon with this code exists.';
                }
            }
        } elseif (!empty($data['couponCodeId'])
            && !CouponCode::where('store_id', $storeId)->where('id', $data['couponCodeId'])->exists()) {
            $errors['couponCodeId'][] = 'The selected coupon does not exist.';
        }
        unset($data['couponCode']);

        if (!empty($data['phrases'])) {
            $names = array_map(fn ($p) => $p['phraseName'], $data['phrases']);
            $duplicates = array_values(array_unique(array_diff_assoc($names, array_unique($names))));
            if ($duplicates) {
                $errors['phrases'][] = 'Duplicate phrase name: ' . implode(', ', $duplicates);
            }
        }

        return [$data, $errors ?: null];
    }

    /**
     * Updates phrases by id, or by name for new rows. Phrases not sent are kept.
     *
     * @return array<string, array<int, string>>|null
     */
    private function savePhrases(AbandonedCartEmailTemplate $template, ?array $phrases): ?array
    {
        if (!$phrases) {
            return null;
        }

        $existing = AbandonedCartEmailPhrase::where('template_id', $template->id)->get();
        $defaults = AbandonedCartDefaultTemplate::phrases();

        foreach ($phrases as $p) {
            if (!empty($p['id'])) {
                $row = $existing->firstWhere('id', (int) $p['id']);
                if (!$row) {
                    return ['phrases' => ['Phrase ' . $p['id'] . ' does not belong to this template.']];
                }
            } else {
                // A new row with an existing name updates that phrase.
                $row = $existing->firstWhere('phrase_name', $p['phraseName']);
            }

            $clash = $existing->first(fn ($e) => $e->phrase_name === $p['phraseName'] && (!$row || $e->id !== $row->id));
            if ($clash) {
                return ['phrases' => ['Duplicate phrase name: ' . $p['phraseName']]];
            }

            if ($row) {
                $row->update([
                    'phrase_name'  => $p['phraseName'],
                    'phrase_value' => (string) ($p['phraseValue'] ?? ''),
                ]);
            } else {
                $existing->push(AbandonedCartEmailPhrase::create([
                    'template_id'  => $template->id,
                    'phrase_name'  => $p['phraseName'],
                    'phrase_value' => (string) ($p['phraseValue'] ?? ''),
                    'is_system'    => array_key_exists($p['phraseName'], $defaults),
                ]));
            }
        }

        return null;
    }

    /**
     * @return array{0: array{subject: string, html: string, text: string}|null, 1: JsonResponse|null}
     */
    private function renderForEditor(Request $request, ?int $id): array
    {
        $storeId = $this->storeId();
        $input = ApiCase::camelInput($request->all());

        $validator = Validator::make($input, [
            'subject'               => ['sometimes', 'nullable', 'string', 'max:255'],
            'bodyHtml'              => ['sometimes', 'nullable', 'string', 'max:1000000'],
            'couponCodeId'          => ['sometimes', 'nullable', 'integer'],
            'phrases'               => ['sometimes', 'nullable', 'array'],
            'phrases.*.phraseName'  => ['required', 'string', 'max:100'],
            'phrases.*.phraseValue' => ['nullable', 'string', 'max:65000'],
        ]);
        if ($validator->fails()) {
            return [null, $this->validationError($validator->errors()->toArray())];
        }
        $data = $validator->validated();

        if ($id !== null) {
            $template = $this->findTemplate($id);
            if (!$template) {
                return [null, $this->notFound()];
            }
            $subject = $template->subject;
            $html = $template->body_html;
            $phrases = $this->service->phraseMap($template);
            $coupon = $template->coupon;
        } else {
            $subject = AbandonedCartDefaultTemplate::SUBJECT;
            $html = AbandonedCartDefaultTemplate::html();
            $phrases = AbandonedCartDefaultTemplate::phrases();
            $coupon = null;
        }

        if (array_key_exists('subject', $data)) {
            $subject = $data['subject'];
        }
        if (array_key_exists('bodyHtml', $data)) {
            $html = $data['bodyHtml'];
        }
        if (!empty($data['phrases'])) {
            $phrases = array_merge($phrases, $this->service->phraseMapFromInput($data['phrases']));
        }
        if (array_key_exists('couponCodeId', $data)) {
            $coupon = $data['couponCodeId']
                ? CouponCode::where('store_id', $storeId)->find($data['couponCodeId'])
                : null;
        }

        return [
            $this->service->render($subject, $html, $phrases, AbandonedCartEmailContext::sample($storeId, $coupon)),
            null,
        ];
    }

    private function templateResponse(AbandonedCartEmailTemplate $template, string $message, int $status = 200): JsonResponse
    {
        $template->loadMissing(['phrases', 'coupon']);
        $count = $this->service->sentCounts($template->store_id, [$template->id])[$template->id] ?? 0;

        return response()->json([
            'status'  => true,
            'message' => $message,
            'data'    => $this->service->payload($template, $count, true),
        ], $status);
    }

    private function validationError(array $errors): JsonResponse
    {
        return response()->json([
            'status'  => false,
            'message' => collect($errors)->flatten()->first() ?? 'Validation failed.',
            'errors'  => $errors,
        ], 422);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Template not found.'], 404);
    }
}
