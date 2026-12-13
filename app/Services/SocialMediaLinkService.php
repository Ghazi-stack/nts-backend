<?php

namespace App\Services;

use App\Models\SocialMediaLink;
use App\Support\SocialMediaNetworks;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Storefront > Social media links.
 *
 * Every store sees all networks of SocialMediaNetworks; a network without a
 * row has no URL and is not live. Live links (position set) are shown on the
 * storefront in position order, at most SocialMediaNetworks::MAX_LIVE.
 */
class SocialMediaLinkService
{
    /**
     * All networks with their saved URL and position: live links first (by
     * position), then the others in catalog order.
     *
     * @return list<array{network: string, name: string, url: ?string, position: ?int, isLive: bool}>
     */
    public function all(int|string $storeId): array
    {
        $saved = SocialMediaLink::where('store_id', $storeId)->get()->keyBy('network');

        $links = [];
        foreach (SocialMediaNetworks::keys() as $network) {
            $row = $saved->get($network);
            $position = $row?->position;

            $links[] = [
                'network'  => $network,
                'name'     => SocialMediaNetworks::name($network),
                'url'      => $row?->url,
                'position' => $position,
                'isLive'   => $position !== null,
            ];
        }

        usort($links, fn (array $a, array $b) => $this->compare($a, $b));

        return $links;
    }

    /**
     * Live links with a URL, in storefront order.
     *
     * @return list<array{network: string, name: string, url: string, position: int}>
     */
    public function live(int|string $storeId): array
    {
        return SocialMediaLink::where('store_id', $storeId)
            ->whereNotNull('position')
            ->whereNotNull('url')
            ->whereIn('network', SocialMediaNetworks::keys())
            ->orderBy('position')
            ->get()
            ->map(fn (SocialMediaLink $row) => [
                'network'  => $row->network,
                'name'     => SocialMediaNetworks::name($row->network),
                'url'      => $row->url,
                'position' => $row->position,
            ])
            ->values()
            ->all();
    }

    /**
     * Saves the given links. Networks left out of $links keep their saved URL
     * and position. Live positions are renumbered 1..n in the resulting order.
     *
     * @param list<array{network: string, url?: ?string, position?: ?int}> $links
     *
     * @throws ValidationException when more than MAX_LIVE links would be live,
     *                             or a live link has no URL
     */
    public function save(int|string $storeId, array $links): array
    {
        DB::connection('tenant')->transaction(function () use ($storeId, $links) {
            $saved = SocialMediaLink::where('store_id', $storeId)
                ->lockForUpdate()
                ->get()
                ->keyBy('network');

            // Resulting state: saved values, overwritten by the submitted ones.
            $state = [];
            foreach (SocialMediaNetworks::keys() as $network) {
                $row = $saved->get($network);
                $state[$network] = ['url' => $row?->url, 'position' => $row?->position];
            }
            $submitted = [];
            foreach ($links as $index => $link) {
                $network = $link['network'];
                $submitted[$network] = $index;
                if (array_key_exists('url', $link)) {
                    $url = is_string($link['url']) ? trim($link['url']) : null;
                    $state[$network]['url'] = $url === '' ? null : $url;
                }
                if (array_key_exists('position', $link)) {
                    $state[$network]['position'] = $link['position'] === null ? null : (int) $link['position'];
                }
            }

            $errors = [];
            foreach ($state as $network => $values) {
                if ($values['position'] !== null && $values['url'] === null) {
                    $key = isset($submitted[$network]) ? "links.{$submitted[$network]}.url" : 'links';
                    $errors[$key][] = SocialMediaNetworks::name($network) . ' is live on the storefront, so it needs a URL.';
                }
            }

            $live = array_filter($state, fn (array $values) => $values['position'] !== null);
            if (count($live) > SocialMediaNetworks::MAX_LIVE) {
                $errors['links'][] = 'At most ' . SocialMediaNetworks::MAX_LIVE . ' social media links can be live on the storefront.';
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            // Renumber live links 1..n; equal positions keep catalog order.
            uksort($live, fn (string $a, string $b) => [$live[$a]['position'], SocialMediaNetworks::sortIndex($a)]
                <=> [$live[$b]['position'], SocialMediaNetworks::sortIndex($b)]);
            $position = 0;
            foreach (array_keys($live) as $network) {
                $state[$network]['position'] = ++$position;
            }

            foreach ($state as $network => $values) {
                $row = $saved->get($network);

                if ($values['url'] === null && $values['position'] === null) {
                    $row?->delete();
                    continue;
                }

                if ($row) {
                    $row->fill($values);
                    if ($row->isDirty()) {
                        $row->save();
                    }
                } else {
                    SocialMediaLink::create(['store_id' => $storeId, 'network' => $network] + $values);
                }
            }
        });

        return $this->all($storeId);
    }

    private function compare(array $a, array $b): int
    {
        if ($a['isLive'] !== $b['isLive']) {
            return $a['isLive'] ? -1 : 1;
        }

        if ($a['isLive'] && $a['position'] !== $b['position']) {
            return $a['position'] <=> $b['position'];
        }

        return SocialMediaNetworks::sortIndex($a['network']) <=> SocialMediaNetworks::sortIndex($b['network']);
    }
}
