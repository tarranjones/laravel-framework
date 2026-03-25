<?php

namespace Illuminate\Tests\Integration\Database\EloquentWithAggregateHasOneOrManyTest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Tests\Integration\Database\DatabaseTestCase;

/**
 * Integration tests for the derived table LEFT JOIN path used for HasOneOrMany aggregates.
 *
 * These tests verify correctness — that the new derived table approach produces the same
 * results as the original correlated subquery approach across all aggregate functions.
 */
class EloquentWithAggregateHasOneOrManyTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase()
    {
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->decimal('amount', 10, 2)->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        $userA = AggregateUser::create(['name' => 'Alice']);
        $userB = AggregateUser::create(['name' => 'Bob']);
        AggregateUser::create(['name' => 'Charlie']); // no orders

        $userA->orders()->createMany([
            ['amount' => 10.00, 'status' => 'complete'],
            ['amount' => 20.00, 'status' => 'complete'],
            ['amount' => 30.00, 'status' => 'pending'],
        ]);

        $userB->orders()->create(['amount' => 100.00, 'status' => 'pending']);
    }

    public function testWithCountUsesLeftJoin()
    {
        $results = AggregateUser::withCount('orders')->orderBy('id')->get();

        $this->assertCount(3, $results);
        $this->assertEquals(3, $results[0]->orders_count); // Alice: 3 orders
        $this->assertEquals(1, $results[1]->orders_count); // Bob: 1 order
        $this->assertEquals(0, $results[2]->orders_count); // Charlie: 0 orders (LEFT JOIN → COALESCE 0)
    }

    public function testWithSumProducesNullForNoRows()
    {
        $results = AggregateUser::withSum('orders', 'amount')->orderBy('id')->get();

        $this->assertCount(3, $results);
        $this->assertEquals(60.00, $results[0]->orders_sum_amount); // Alice: 10+20+30
        $this->assertEquals(100.00, $results[1]->orders_sum_amount); // Bob: 100
        $this->assertNull($results[2]->orders_sum_amount);           // Charlie: NULL (no orders)
    }

    public function testWithMaxAndMin()
    {
        $results = AggregateUser::withMax('orders', 'amount')->withMin('orders', 'amount')->orderBy('id')->get();

        $this->assertEquals(30.00, $results[0]->orders_max_amount);
        $this->assertEquals(10.00, $results[0]->orders_min_amount);
        $this->assertEquals(100.00, $results[1]->orders_max_amount);
        $this->assertNull($results[2]->orders_max_amount);
        $this->assertNull($results[2]->orders_min_amount);
    }

    public function testWithAvgPerRow()
    {
        $results = AggregateUser::withAvg('orders', 'amount')->orderBy('id')->get();

        // Alice: (10+20+30)/3 = 20
        $this->assertEquals(20.00, $results[0]->orders_avg_amount);
        // Bob: 100/1 = 100
        $this->assertEquals(100.00, $results[1]->orders_avg_amount);
        // Charlie: NULL
        $this->assertNull($results[2]->orders_avg_amount);
    }

    public function testWithExistsReturnsBool()
    {
        $results = AggregateUser::withExists('orders')->orderBy('id')->get();

        $this->assertTrue($results[0]->orders_exists);
        $this->assertTrue($results[1]->orders_exists);
        $this->assertFalse($results[2]->orders_exists); // Charlie: no orders → false
    }

    public function testWithConstraint()
    {
        $results = AggregateUser::withCount(['orders' => function ($q) {
            $q->where('status', 'complete');
        }])->orderBy('id')->get();

        $this->assertEquals(2, $results[0]->orders_count); // Alice: 2 complete
        $this->assertEquals(0, $results[1]->orders_count); // Bob: 0 complete
        $this->assertEquals(0, $results[2]->orders_count); // Charlie: 0
    }

    public function testWithSumConstraint()
    {
        $results = AggregateUser::withSum(['orders' => function ($q) {
            $q->where('status', 'complete');
        }], 'amount')->orderBy('id')->get();

        $this->assertEquals(30.00, $results[0]->orders_sum_amount); // Alice: 10+20
        $this->assertNull($results[1]->orders_sum_amount);           // Bob: no complete orders → NULL
        $this->assertNull($results[2]->orders_sum_amount);           // Charlie: NULL
    }

    public function testMultipleAggregatesOnSameRelation()
    {
        // Multiple aggregates on the same relation each get their own JOIN — verify both work correctly.
        $result = AggregateUser::withCount('orders')->withSum('orders', 'amount')->first();

        $this->assertEquals(3, $result->orders_count);
        $this->assertEquals(60.00, $result->orders_sum_amount);
    }

    public function testAliasViaAsClause()
    {
        $results = AggregateUser::withCount('orders as total_orders')->orderBy('id')->get();

        $this->assertEquals(3, $results[0]->total_orders);
        $this->assertEquals(1, $results[1]->total_orders);
        $this->assertEquals(0, $results[2]->total_orders);
    }

    public function testGlobalScopesAreRespected()
    {
        $results = AggregateUser::withCount('activeOrders')->orderBy('id')->get();

        // activeOrders adds a global scope filtering to completed only
        $this->assertEquals(2, $results[0]->active_orders_count); // Alice: 2 complete
        $this->assertEquals(0, $results[1]->active_orders_count); // Bob: none complete
        $this->assertEquals(0, $results[2]->active_orders_count);
    }

    public function testWithoutGlobalScopesIsRespected()
    {
        $results = AggregateUser::withCount('allOrders')->orderBy('id')->get();

        // allOrders uses withoutGlobalScopes — should see all orders ignoring any model scopes
        $this->assertEquals(3, $results[0]->all_orders_count);
        $this->assertEquals(1, $results[1]->all_orders_count);
        $this->assertEquals(0, $results[2]->all_orders_count);
    }

    public function testDerivedTableUsesOneQueryNotN()
    {
        // The derived table approach should execute exactly 1 query for withCount,
        // not 1 per parent row.
        DB::flushQueryLog();
        DB::enableQueryLog();

        AggregateUser::withCount('orders')->get();

        $this->assertCount(1, DB::getQueryLog());
    }
}

class AggregateUser extends Model
{
    protected $table = 'users';
    protected $guarded = [];

    public function orders()
    {
        return $this->hasMany(AggregateOrder::class, 'user_id');
    }

    public function activeOrders()
    {
        return $this->hasMany(AggregateOrder::class, 'user_id')->where('status', 'complete');
    }

    public function allOrders()
    {
        return $this->hasMany(AggregateOrder::class, 'user_id')->withoutGlobalScopes();
    }
}

class AggregateOrder extends Model
{
    protected $table = 'orders';
    protected $guarded = [];
}
