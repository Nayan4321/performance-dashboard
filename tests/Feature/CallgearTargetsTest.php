<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Dashboard;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\Tag;
use App\Models\User;
use Database\Seeders\CallgearPerformanceDashboardSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CallgearTargetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_revenue_target_commission_and_call_tags_for_callgear_agents(): void
    {
        $this->seed(DatabaseSeeder::class);
        \App\Models\Setting::put('callgear.revenue_payments', 'paid'); // the cash/card-only rule
        $this->seed(CallgearPerformanceDashboardSeeder::class);
        $callgear = Tag::idsFor([\App\Models\Tag::AGENTS])[0];
        $lead = Tag::idsFor(['Team lead'])[0];
        foreach (range(1, 5) as $i) {
            Employee::create(['source' => 'zenoti', 'first_name' => "Agent$i", 'last_name' => 'X', 'is_active' => true])->tags()->attach($callgear);
        }
        $ladies = Employee::where('first_name', 'like', 'Agent%')->orderBy('id')->get();
        $kawther = Employee::create(['source' => 'zenoti', 'first_name' => 'Kawther', 'last_name' => 'A', 'is_active' => true]);
        $kawther->tags()->attach([$callgear, $lead]);
        $a1 = $ladies[0];
        $line = fn (array $x) => Sale::create($x + ['zenoti_id' => uniqid(), 'sold_at' => now(), 'item_type' => 'Service', 'status' => 'Closed', 'net_amount' => 100000]);
        $line(['created_by_employee_id' => $a1->id, 'raw' => ['payment_type' => 'Card']]);                 // counts
        $line(['created_by_employee_id' => $a1->id, 'employee_id' => $ladies[3]->id, 'raw' => ['payment_type' => 'Cash']]); // counts for her (she created the invoice)
        $line(['employee_id' => $a1->id, 'created_by_employee_id' => null]);                   // sold by her, invoice not hers: not counted
        $line(['created_by_employee_id' => $a1->id, 'item_type' => 'Product']);                           // not a service
        $line(['created_by_employee_id' => $a1->id, 'status' => 'Open']);                                 // not closed
        $line(['created_by_employee_id' => $a1->id, 'raw' => ['payment_type' => 'Gift Cards']]);          // excluded payment
        $line(['created_by_employee_id' => $ladies[1]->id, 'raw' => ['payment_type' => 'Custom-Financial'], 'net_amount' => 650000]);
        $line(['created_by_employee_id' => $kawther->id, 'net_amount' => 50000]);                          // lead: shown, not in split

        $d = Dashboard::where('name', CallgearPerformanceDashboardSeeder::NAME)->firstOrFail();
        $admin = User::where('email', 'admin@your-domain.com')->first() ?? User::first();
        $get = fn (string $title) => $this->actingAs($admin)->getJson(route('dashboards.widget-data', [$d, $d->widgets()->where('title', $title)->firstOrFail()]))->assertOk()->json();

        $rev = $get('Revenue');
        $this->assertSame('agent_bars', $rev['type']);
        $this->assertEquals(160000, $rev['target_each']); // 800k / 5, team lead not counted
        $i = array_search($a1->id, $rev['keys'], true);
        $this->assertEquals(200000, $rev['values'][$i]);
        $this->assertEquals(125, $rev['percents'][$i]);
        $this->assertStringContainsString('(team lead)', implode(',', $rev['labels']));
        $this->assertEquals(850000, $rev['counted']);

        // Clicking an agent lists every line she sold or invoiced, and whether it counts.
        $revW = $d->widgets()->where('title', 'Revenue')->firstOrFail();
        $rec = $this->actingAs($admin)->getJson(route('dashboards.widget-records', [$d, $revW]).'?field=employee&key='.$a1->id)->assertOk()->json();
        $counted = collect($rec['rows'])->map(fn ($r) => end($r));
        $this->assertSame(2, $counted->filter(fn ($c) => $c === 'Yes')->count());
        $this->assertContains('No: Invoice creator not matched to an employee', $counted->all());
        $this->assertContains('No: Paid by Gift Cards', $counted->all());
        $this->assertStringContainsString('200,000', $rec['note']);
        $this->actingAs($admin)->get(route('dashboards.widget-records', [$d, $revW]).'?field=employee&key='.$a1->id.'&format=csv')->assertOk();

        // Revenue = Cash + Card + Custom-Financial amounts when Zenoti sends them per payment type.
        $amt = fn (array $raw, $net = 100) => \App\Support\WidgetQuery::agentRevenueAmount((object) ['raw' => $raw, 'net_amount' => $net]);
        $this->assertSame([500.0, 'cash + card + custom_financial'], $amt(['cash' => 200, 'card' => '250', 'custom_financial' => 50, 'gift_card' => 900, 'prepaid_card' => 10, 'payment_type' => 'Card', 'card_count' => 3]));
        $this->assertSame([70.0, 'Cash + Custom-Financial'], $amt(['payments' => [['type' => 'Cash', 'amount' => 40], ['type' => 'Gift Card', 'amount' => 60], ['type' => 'Custom-Financial', 'amount' => 30]]]));
        // Default: the Sales (Inc. Tax) column the client's report totals.
        $this->assertSame([105.0, 'Sales (Inc. Tax)'], $amt(['payment_type' => 'Card', 'sales_inc_tax' => 105, 'collected' => 105]));
        $this->assertSame([100.0, 'Sales (Exc. Tax): Sales (Inc. Tax) not sent'], $amt(['payment_type' => 'Card']));
        // "Custom - Qlub" is a custom-financial payment; Prepaid Card doesn't (Nayan, 2026-11-03); gift cards and packages alone don't.
        $line = fn (string $pay) => \App\Support\WidgetQuery::agentRevenueExclusion((object) ['item_type' => 'Service', 'status' => 'Closed', 'raw' => ['payment_type' => $pay]]);
        $this->assertNull($line('Custom - Qlub'));
        $this->assertNull($line('Card,Gift Card(GFS 01871)'));
        $this->assertSame('Paid by Gift Card(GFS 01871)', $line('Gift Card(GFS 01871)'));
        $this->assertNotNull($line('Prepaid Card(M21259)'));
        $this->assertSame('Paid by Package - Full Body (5+2)', $line('Package - Full Body (5+2)'));
        // The period follows the invoice closed date, like the report (sold 29 Sep, closed 5 Oct = October).
        $sold = (object) ['sold_at' => '2026-09-29', 'raw' => ['sale_date' => '2026-09-29T00:00:00', 'invoice_closed_date' => '2026-10-05T12:00:00']];
        $this->assertTrue(\App\Support\WidgetQuery::closedWithin($sold, '2026-10-01', '2026-10-31'));
        $this->assertFalse(\App\Support\WidgetQuery::closedWithin($sold, '2026-09-01', '2026-09-30'));
        // The column the client totals can be switched on the widget form (shared by all revenue widgets).
        $rw = $d->widgets()->where('title', 'Revenue')->firstOrFail();
        $this->actingAs($admin)->put(route('widgets.update', [$d, $rw]), ['title' => 'Revenue', 'type' => 'agent_revenue', 'dataset' => 'sales', 'aggregate' => 'sum',
            'metric_field' => 'net_amount', 'width' => 12, 'date_range' => 'this_month', 'options' => ['team_target' => 800000, 'lead_tag' => 'Team lead', 'amount_column' => 'collected']])->assertRedirect();
        $this->assertSame([105.0, 'Collected'], $amt(['payment_type' => 'Card', 'collected' => 105]));
        $this->assertSame([100.0, 'Sales (Exc. Tax): Collected not sent'], $amt(['payment_type' => 'Card']));
        \App\Models\Setting::put('callgear.revenue_column', null);

        $com = $get('Commission');
        $this->assertEquals(0.6, $com['rate']); // the whole group (lead included) made 900k
        $row = collect($com['rows'])->firstWhere('key', $ladies[1]->id);
        $this->assertEquals(3900, $row['commission']);
        $this->assertNull(collect($com['rows'])->firstWhere('key', $kawther->id)['commission']);

        $group = $get('Group target and commission');
        $this->assertSame('group_target', $group['type']);
        $this->assertEquals(900000, $group['total']);
        $this->assertEquals([700000, 128.6], [$group['target'], $group['pct_of_target']]); // % of the 700k target reached
        $this->assertEquals(0.6, $group['rate']);
        $this->assertEquals(1000000, $group['next']);
        $this->assertEquals(0.7, $group['next_rate']);
        $this->assertEquals(100000, $group['to_next']);
        $this->assertEquals(900000, max(array_filter($group['values'], fn ($v) => $v !== null)));

        // Each tier split equally between all 6 agents: 700k / 6 = 116,667 at 0.4% ... 1M / 6 = 166,667 at 0.7%.
        $tierRev = $get('Revenue vs group tiers (equal share)');
        $this->assertSame('tier_bars', $tierRev['type']);
        $this->assertEquals(6, $tierRev['agents']);
        $this->assertEquals(round(1000000 / 6, 2), $tierRev['shares'][3][0]);
        $r1 = collect($tierRev['rows'])->firstWhere('key', $a1->id);       // 200k: past the 1M / 6 share
        $this->assertEquals(0.7, $r1['rate']);
        $this->assertEquals(1400, $r1['commission']);
        $rk = collect($tierRev['rows'])->firstWhere('key', $kawther->id);  // 50k: below every share
        $this->assertEquals(0, $rk['rate']);
        $this->assertEquals(round(700000 / 6 - 50000, 2), $rk['to_next']);
        $this->assertNotNull($d->widgets()->where('title', 'Revenue')->where('type', 'agent_revenue')->first());

        Call::create(['external_id' => 't1', 'employee_id' => $a1->id, 'started_at' => now(), 'tags' => 'Outgoing new sale, Processed']);
        Call::create(['external_id' => 't2', 'employee_id' => $a1->id, 'started_at' => now(), 'tags' => 'Outgoing new sale']);
        Call::create(['external_id' => 't3', 'employee_id' => $ladies[2]->id, 'started_at' => now(), 'tags' => 'Incoming booking call']);
        $tags = $get('Call results by tag');
        $series = collect($tags['series'])->keyBy('name');
        $this->assertEquals(2, array_sum($series['Outgoing new sale']['data']));
        $this->assertEquals(1, array_sum($series['Incoming booking call']['data']));

        // Tiers are editable on the widget form.
        $w = $d->widgets()->where('title', 'Commission')->first();
        $this->actingAs($admin)->put(route('widgets.update', [$d, $w]), ['title' => 'Commission', 'type' => 'agent_commission', 'dataset' => 'sales', 'aggregate' => 'sum',
            'metric_field' => 'net_amount', 'width' => 12, 'date_range' => 'this_month', 'options' => ['team_target' => 800000, 'lead_tag' => 'Team lead', 'tiers_text' => "700000 = 0.4\n900,000 = 0.6"]])->assertRedirect();
        $this->assertEquals([[700000, 0.4], [900000, 0.6]], $w->fresh()->option('tiers'));
        $this->assertEquals(0.6, $get('Commission')['rate']);

        $this->actingAs($admin)->get(route('dashboards.show', $d))->assertOk();
    }

    public function test_scorecard_counts_clients_attended_and_their_sales(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(CallgearPerformanceDashboardSeeder::class);
        $tag = Tag::idsFor([Tag::AGENTS])[0];
        $a = Employee::create(['source' => 'zenoti', 'first_name' => 'Agent', 'last_name' => 'One', 'is_active' => true]);
        $a->tags()->attach($tag);
        $g1 = \App\Models\Guest::create(['first_name' => 'G1', 'last_name' => 'X', 'registered_at' => now()]);
        $g2 = \App\Models\Guest::create(['first_name' => 'G2', 'last_name' => 'X', 'registered_at' => now()]);
        $g3 = \App\Models\Guest::create(['first_name' => 'G3', 'last_name' => 'X', 'registered_at' => now()]);
        Call::create(['external_id' => 'c1', 'employee_id' => $a->id, 'guest_id' => $g1->id, 'started_at' => now()]);
        Call::create(['external_id' => 'c2', 'employee_id' => $a->id, 'guest_id' => $g1->id, 'started_at' => now()]); // same client again
        Call::create(['external_id' => 'c3', 'employee_id' => $a->id, 'guest_id' => $g2->id, 'started_at' => now()]);
        Call::create(['external_id' => 'c4', 'employee_id' => $a->id, 'started_at' => now()]);                         // unknown number
        $sale = fn ($g, $amt) => Sale::create(['zenoti_id' => uniqid(), 'guest_id' => $g->id, 'sold_at' => now(), 'item_type' => 'Service', 'status' => 'Closed', 'net_amount' => $amt]);
        $sale($g1, 300);
        $sale($g2, 200);
        $sale($g3, 999); // never called

        $d = Dashboard::where('name', CallgearPerformanceDashboardSeeder::NAME)->firstOrFail();
        $w = $d->widgets()->where('type', 'agent_clients')->firstOrFail();
        $admin = User::where('email', 'admin@your-domain.com')->first() ?? User::first();
        $data = $this->actingAs($admin)->getJson(route('dashboards.widget-data', [$d, $w]))->assertOk()->json();
        $row = collect($data['rows'])->firstWhere('key', $a->id);
        $this->assertSame([2, 500], [$row['clients'], (int) $row['client_sales']]);
        $this->assertContains('clients', $data['clickable']);

        // Clicking it lists those clients' sales.
        $rec = $this->actingAs($admin)->getJson(route('dashboards.widget-records', [$d, $w]).'?field=employee&client_sales=1&key='.$a->id)->assertOk()->json();
        $this->assertSame(2, $rec['total']);
        $this->assertStringContainsString('500.00', $rec['note']);
        $this->assertContains('Invoice', array_column($rec['columns'], 0));
    }

    public function test_current_and_future_bookings_per_agent(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(CallgearPerformanceDashboardSeeder::class);
        $a = Employee::create(['source' => 'zenoti', 'first_name' => 'Agent', 'last_name' => 'B', 'is_active' => true]);
        $a->tags()->attach(Tag::idsFor([Tag::AGENTS])[0]);
        $book = fn ($start, $price, $status = 'Open & confirmed', $bookedAt = null) => \App\Models\Appointment::create(['zenoti_id' => uniqid(), 'booked_by_employee_id' => $a->id,
            'start_time' => $start, 'booked_at' => $bookedAt ?? now(), 'price' => $price, 'status' => $status]);
        $book(now()->setTime(18, 0), 100);                // today, for today
        $book(now()->addDays(2)->setTime(12, 0), 200);    // today, for later
        $book(now()->addDays(3), 300);                    // today, for later
        $book(now()->addDay(), 999, 'Cancelled');         // cancelled: not counted
        $book(now()->addDays(5), 999, 'Open & confirmed', now()->subDays(3)); // booked earlier: not today

        $d = Dashboard::where('name', CallgearPerformanceDashboardSeeder::NAME)->firstOrFail();
        $w = $d->widgets()->where('type', 'agent_bookings')->firstOrFail();
        $admin = User::where('email', 'admin@your-domain.com')->first() ?? User::first();
        $data = $this->actingAs($admin)->getJson(route('dashboards.widget-data', [$d, $w]))->assertOk()->json();
        $row = collect($data['rows'])->firstWhere('key', $a->id);
        $this->assertSame([1, 100, 2, 500, 3], [$row['same_day'], (int) $row['same_value'], $row['future'], (int) $row['future_value'], $row['total']]);

        $rec = $this->actingAs($admin)->getJson(route('dashboards.widget-records', [$d, $w]).'?field=employee&booking=future&key='.$a->id)->assertOk()->json();
        $this->assertSame(2, $rec['total']);
        $rec = $this->actingAs($admin)->getJson(route('dashboards.widget-records', [$d, $w]).'?field=employee&booking=same&key='.$a->id)->assertOk()->json();
        $this->assertSame(1, $rec['total']);
    }

    public function test_by_default_agent_revenue_counts_every_payment_like_sales_accrual(): void
    {
        $this->seed(DatabaseSeeder::class);
        $line = fn (string $pay, array $raw = []) => (object) ['item_type' => 'Service', 'status' => 'Closed', 'net_amount' => 100, 'raw' => $raw + ['payment_type' => $pay, 'sales_inc_tax' => 105]];
        foreach (['Gift Card(29525)', 'Package - Thai Oil Massage', 'Card', 'Card,Gift Card(30464)'] as $pay) {
            $this->assertNull(\App\Support\WidgetQuery::agentRevenueExclusion($line($pay)), $pay);
        }
        // The whole line counts, not only the cash/card part of it.
        $this->assertEquals(105, \App\Support\WidgetQuery::agentRevenueAmount($line('Card,Gift Card(1)', ['card' => 40]))[0]);
        $this->assertNotNull(\App\Support\WidgetQuery::agentRevenueExclusion((object) ['item_type' => 'Service', 'status' => 'Open', 'raw' => []]));
        // Prepaid Card is not revenue: a prepaid-only line is left out, and a prepaid part is taken off.
        $this->assertNotNull(\App\Support\WidgetQuery::agentRevenueExclusion($line('Prepaid Card(21156)')));
        $this->assertEquals(75, \App\Support\WidgetQuery::agentRevenueAmount($line('Card,Prepaid Card(21156)', ['prepaid_card' => 30]))[0]);

        \App\Models\Setting::put('callgear.revenue_payments', 'paid');
        $this->assertNotNull(\App\Support\WidgetQuery::agentRevenueExclusion($line('Gift Card(29525)')));
        $this->assertEquals(40, \App\Support\WidgetQuery::agentRevenueAmount($line('Card,Gift Card(1)', ['card' => 40]))[0]);
    }
}
