<?php

namespace App\Services;

use App\Exports\OrdersExport;
use App\Models\Order;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Writes an order export file: CSV or XML, all columns of the default
 * template or the columns of a custom one.
 */
class OrderExportWriter
{
    public const FORMATS = ['csv', 'xml'];

    /** The exportable columns: camelCase key => heading, in default order. */
    public static function columns(int $storeId): array
    {
        $columns = [];
        foreach ((new OrdersExport($storeId))->headings() as $heading) {
            $columns[Str::camel(strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $heading))))] = $heading;
        }

        return $columns;
    }

    /**
     * @param array<int, string> $orderNumbers empty: every placed order
     * @param array<int, string>|null $columnKeys null: every column
     * @return array{path: string, rowCount: int} a temporary file the caller removes
     */
    public function write(int $storeId, string $format, array $orderNumbers = [], ?array $columnKeys = null): array
    {
        $exporter = new OrdersExport($storeId);
        $all = self::columns($storeId);
        $positions = array_flip(array_keys($all));
        $keys = array_values(array_filter($columnKeys ?: array_keys($all), fn ($key) => isset($all[$key])));
        if ($keys === []) {
            throw new RuntimeException('No known columns to export.');
        }

        $path = tempnam(sys_get_temp_dir(), 'orders_export_');
        if ($path === false) {
            throw new RuntimeException('Unable to create temporary export file.');
        }

        set_time_limit(0);
        $rowCount = 0;
        try {
            $format === 'xml'
                ? [$row, $finish] = $this->xml($path)
                : [$row, $finish] = $this->csv($path, array_map(fn ($key) => $all[$key], $keys));

            Order::query()
                ->with([
                    'items.product', 'customer', 'store', 'billingInformation',
                    ...(\App\Services\Refunds\OrderRefundService::tablesReady() ? ['refunds:id,order_id,total_amount'] : []),
                    'notes:id,order_id,note', 'payment',
                    'shipment:id,order_id,tracking_number,tracking_carrie,date_shipped,shipping_method,shipped_by,packing_slip_note',
                    'manualDiscounts:id,order_id,discount_amount',
                    OrderFulfillment::itemsReady() ? 'shipments.items' : 'shipments',
                    // The "Shipping Addresses" column of multi-address orders.
                    ...(\App\Models\OrderConsignment::installed() ? ['consignments'] : []),
                ])
                ->where('store_id', $storeId)
                ->where('is_draft', 0)
                ->when($orderNumbers !== [], fn ($query) => $query->whereIn('order_number', $orderNumbers))
                ->chunkById(500, function ($orders) use ($exporter, $positions, $keys, $row, &$rowCount) {
                    foreach ($orders as $order) {
                        $values = array_values($exporter->map($order));
                        $record = [];
                        foreach ($keys as $key) {
                            $record[$key] = $values[$positions[$key]] ?? '';
                        }
                        $row($record);
                        $rowCount++;
                    }
                });
            $finish();
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return ['path' => $path, 'rowCount' => $rowCount];
    }

    /** @return array{0: callable, 1: callable} */
    private function csv(string $path, array $headings): array
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open temporary export file.');
        }
        fputcsv($handle, $headings);

        return [
            fn (array $record) => fputcsv($handle, array_values($record)),
            fn () => fclose($handle),
        ];
    }

    /** @return array{0: callable, 1: callable} */
    private function xml(string $path): array
    {
        $xml = new \XMLWriter();
        $xml->openUri($path);
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('orders');

        return [
            function (array $record) use ($xml) {
                $xml->startElement('order');
                foreach ($record as $key => $value) {
                    // Control characters and invalid UTF-8 are not allowed in XML.
                    $text = mb_scrub((string) $value, 'UTF-8');
                    $xml->writeElement($key, preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '');
                }
                $xml->endElement();
                $xml->flush();
            },
            function () use ($xml) {
                $xml->endElement();
                $xml->endDocument();
                $xml->flush();
            },
        ];
    }
}
