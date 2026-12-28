<?php

namespace App\Http\Resources;

use App\Models\Promotion;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class PromotionResource extends JsonResource
{
    public function toArray($request)
    {
        if ($this->resource instanceof Promotion) {
            return $this->mapOne($this->resource);
        }

        $all = $this->resource instanceof Collection
            ? $this->resource
            : collect($this->resource);

        $grouped = $all->groupBy(fn($p) => $p->kind ?: 'automatic');

        return [
            'automatic' => $grouped->get('automatic', collect())->map(fn($p) => $this->mapOne($p))->values(),
            'coupon'    => $grouped->get('coupon', collect())->map(fn($p) => $this->mapOne($p))->values(),
        ];
    }

    private function mapOne($p): array
    {
        return [
            'id'               => $p->id,
            'kind'             => $p->kind,
            'editor'           => $p->editor,
            'name'             => $p->name,
            'displayName'      => $p->display_name,
            'status'           => $p->status,
            'priority'         => (int) $p->priority,
            'currency'         => $p->currency,
            'channel'          => $p->channel,
            'isFeatured'       => (bool) $p->is_featured,
            'featuredMessage'  => $p->featured_message,
            'code'             => $p->code,
            'coupon'           => $p->coupon,
            'codesCount'       => $p->relationLoaded('couponCodes')
                ? $p->couponCodes->count()
                : $p->couponCodes()->count(),
            'maxRedemptions'   => $p->max_redemptions,
            'perCustomerLimit' => $p->per_customer_limit,
            'redemptions'      => $p->redemptions,
            'canCombine'       => (bool) $p->can_combine,
            'stopProcessing'   => (bool) $p->stop_processing,
            'rules'            => $p->conditions,
            // New: why the rules cannot apply at checkout; empty when they can.
            'ruleProblems'     => \App\Services\Promotions\PromotionRules::problems((array) $p->conditions),
            'startDate'         => optional($p->starts_at)->toDateTimeString(),
            'endDate'           => optional($p->ends_at)->toDateTimeString(),
            'schedule'         => $p->schedule,
            'targeting'        => $p->targeting,
            'banners'          => $p->banners,
            'createdAt'        => optional($p->created_at)->toDateTimeString(),
            'updatedAt'        => optional($p->updated_at)->toDateTimeString(),
            // Store timezone and formats (localization settings); the
            // ...Local values feed date/time inputs (send back as
            // startDateLocal / endDateLocal).
            'startDateFormatted' => \App\Support\StoreFormat::dateTime($p->starts_at, $p->store_id),
            'endDateFormatted'   => \App\Support\StoreFormat::dateTime($p->ends_at, $p->store_id),
            'startDateLocal'     => app(\App\Services\StoreLocalization::class)->toLocalInput($p->starts_at, \App\Support\StoreFormat::store($p->store_id)),
            'endDateLocal'       => app(\App\Services\StoreLocalization::class)->toLocalInput($p->ends_at, \App\Support\StoreFormat::store($p->store_id)),
            'createdAtFormatted' => \App\Support\StoreFormat::dateTime($p->created_at, $p->store_id),
            'updatedAtFormatted' => \App\Support\StoreFormat::dateTime($p->updated_at, $p->store_id),
        ];
    }
}
