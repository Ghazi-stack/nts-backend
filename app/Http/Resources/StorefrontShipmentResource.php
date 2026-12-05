<?php

namespace App\Http\Resources;

/**
 * ShipmentResource for the storefront: the nested order is the
 * storefront-safe StorefrontOrderResource instead of OrderResource.
 */
class StorefrontShipmentResource extends ShipmentResource
{
    public function toArray($request)
    {
        $data = parent::toArray($request);

        if (array_key_exists('order', $data)) {
            $data['order'] = $this->when(
                $this->relationLoaded('order') && $this->order,
                fn () => new StorefrontOrderResource($this->order)
            );
        }

        return $data;
    }
}
