<?php

namespace Tests\Feature;

use App\Models\CartShippingRate;
use App\Support\SafeErrorMessage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * cart_shipping_rates keeps state, city and zip NOT NULL (no schema change),
 * but the state is optional for most countries (DE, GB, PK...) and some
 * countries have no postal code. Saving such an address must not fail with
 * "Column 'state' cannot be null".
 */
class CartShippingRateOptionalAddressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant');

        // Same NOT NULL address columns as the real table.
        Schema::connection('tenant')->create('cart_shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('session_id')->nullable();
            $table->string('quote_token')->nullable();
            $table->json('cart_ids')->nullable();
            $table->unsignedBigInteger('shipping_method_id')->nullable();
            $table->string('country');
            $table->string('state');
            $table->string('city');
            $table->string('zip');
            $table->string('service_type')->nullable();
            $table->string('method_type')->nullable();
            $table->decimal('total_charge', 12, 2)->default(0);
            $table->timestamps();
        });
    }

    public function test_an_address_without_state_is_saved_and_updated(): void
    {
        // Germany: no state (the request's "" arrives as null).
        $rate = CartShippingRate::create([
            'store_id' => 1, 'session_id' => 'guest', 'cart_ids' => [1036, 1037],
            'shipping_method_id' => 140, 'country' => 'DE', 'state' => null,
            'city' => 'aba', 'zip' => '90001', 'service_type' => 'flat_rate',
            'method_type' => 'flat_rate', 'total_charge' => 25,
        ]);

        $this->assertSame('', $rate->fresh()->state);
        $this->assertSame('90001', $rate->fresh()->zip);

        // Hong Kong: no state, city or postal code; update path.
        $rate->update(['country' => 'HK', 'state' => null, 'city' => null, 'zip' => null]);

        $fresh = $rate->fresh();
        $this->assertSame(['HK', '', '', ''], [$fresh->country, $fresh->state, $fresh->city, $fresh->zip]);
    }

    public function test_a_given_state_is_kept(): void
    {
        $rate = CartShippingRate::create([
            'store_id' => 1, 'session_id' => 'guest', 'country' => 'US',
            'state' => 'CA', 'city' => 'Los Angeles', 'zip' => '90001', 'total_charge' => 10,
        ]);

        $this->assertSame('CA', $rate->fresh()->state);
    }

    public function test_a_database_error_is_not_shown_to_the_shopper(): void
    {
        $sqlError = new \PDOException("SQLSTATE[23000]: Column 'state' cannot be null");

        $this->assertSame(SafeErrorMessage::GENERIC, SafeErrorMessage::for($sqlError));
        $this->assertSame('Out of delivery zone.', SafeErrorMessage::for(new \RuntimeException('Out of delivery zone.')));
    }
}
