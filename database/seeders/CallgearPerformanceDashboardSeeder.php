<?php

namespace Database\Seeders;

use App\Models\Dashboard;
use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * "Callgear Performance": call-centre agents (employees tagged "Callgear") against
 * 100 calls and 120 talk minutes per day. Safe to re-run: an existing dashboard only gets widgets
 * it never had, and nothing the client changed is overwritten.
 */
class CallgearPerformanceDashboardSeeder extends Seeder
{
    public const NAME = 'Callgear Performance';

    public const TAG = \App\Models\Tag::AGENTS;

    /** Value (price) of the appointments each Callgear agent booked, whoever serves them. */
    public const REVENUE = 'Revenue';

    /** Appointments each agent booked in Zenoti (for any provider or branch). */
    public const BOOKINGS = 'Appointments booked';

    private const BOOKINGS_OPTIONS = ['color' => 'success', 'credit' => 'booked_by'];

    public function run(): void
    {
        if ($existing = Dashboard::where('name', self::NAME)->first()) {
            $this->addNewWidgets($existing);

            return;
        }

        $d = Dashboard::create([
            'name' => self::NAME, 'employee_tag' => self::TAG, 'sort_order' => 0,
            'description' => 'Agents tagged Call agents · targets 100 calls and 120 talk minutes per day',
        ]);
        $targets = ['target_calls' => 100, 'target_minutes' => 120];

        // [title, type, aggregate, field, group_by, width, options, date_range, dataset (default calls)]
        $widgets = [
            ['Calls today', 'stat', 'count', null, null, 3, ['icon' => 'telephone', 'color' => 'primary'], 'today'],
            ['Calls this month', 'stat', 'count', null, null, 3, ['icon' => 'telephone-outbound', 'color' => 'info'], 'this_month'],
            ['Talk time this month (min)', 'stat', 'talk_minutes', null, null, 3, ['icon' => 'clock-history', 'color' => 'warning'], 'this_month'],
            ['Average call length (sec)', 'stat', 'avg', 'duration_seconds', null, 3, ['icon' => 'stopwatch', 'color' => 'secondary'], 'this_month'],
            ['Calls per day vs target (100)', 'agent_bars', 'count', null, null, 6, $targets + ['metric' => 'calls'], 'this_month'],
            ['Talk minutes per day vs target (120)', 'agent_bars', 'count', null, null, 6, $targets + ['metric' => 'talk'], 'this_month'],
            ['Agent scorecard (who is high or low)', 'agent_table', 'count', null, null, 12, $targets, 'this_month'],
            [self::CLIENTS_SPEC['title'], 'agent_clients', 'count', null, null, 12, [], 'this_month'],
            [self::BOOKINGS_SPLIT_SPEC['title'], 'agent_bookings', 'count', null, null, 12, self::BOOKINGS_SPLIT_SPEC['options'], 'today', 'appointments'],
            ['Call results by tag', 'agent_tags', 'count', null, null, 12, [], 'this_month'],
            [self::BRANCH_SPEC['title'], 'hbar', 'count', null, 'branch', 12, self::BRANCH_SPEC['options'], 'this_month'],
            [self::REVENUE, 'agent_revenue', 'sum', 'net_amount', null, 12, self::REVENUE_SPEC['options'], 'this_month', 'sales'],
            [self::GROUP_SPEC['title'], 'agent_group_target', 'sum', 'net_amount', null, 12, self::GROUP_SPEC['options'], 'this_month', 'sales'],
            [self::TIER_REVENUE_SPEC['title'], 'agent_tier_revenue', 'sum', 'net_amount', null, 12, self::TIER_REVENUE_SPEC['options'], 'this_month', 'sales'],
            [self::COMMISSION_SPEC['title'], 'agent_commission', 'sum', 'net_amount', null, 12, self::COMMISSION_SPEC['options'], 'this_month', 'sales'],
            [self::BOOKINGS, 'hbar', 'count', null, 'employee', 12, self::BOOKINGS_OPTIONS, 'this_month', 'appointments'],
            ['Calls per day', 'area', 'count', null, 'day', 8, ['color' => 'primary'], 'this_month'],
            ['Calls by status', 'donut', 'count', null, 'status', 4, [], 'this_month'],
        ];

        foreach ($widgets as $i => $w) {
            [$title, $type, $agg, $field, $group, $width, $options, $range] = $w;
            $d->widgets()->create([
                'title' => $title, 'type' => $type, 'dataset' => $w[8] ?? 'calls', 'aggregate' => $agg, 'metric_field' => $field,
                'group_by' => $group, 'width' => $width, 'filters' => [], 'options' => $options ?: null, 'position' => $i, 'date_range' => $range,
            ]);
        }
        Setting::put(self::ADDED_KEY, json_encode(array_keys($this->newWidgets())));
    }

    /**
     * Revenue per agent this month as the client's Zenoti Sales-Accrual report counts it (services, closed,
     * cash / card / custom-financial), against the 800,000 AED team target split between the agents
     * (the one tagged "Team lead" is not in the split).
     */
    private const REVENUE_SPEC = ['type' => 'agent_revenue', 'group_by' => null, 'date_range' => 'this_month', 'dataset' => 'sales', 'aggregate' => 'sum',
        'metric_field' => 'net_amount', 'options' => ['team_target' => 800000, 'lead_tag' => 'Team lead']];

    /** Commission tier the team total reached (from 700k at 0.4% to 1M at 0.7%), per agent. */
    private const COMMISSION_SPEC = ['title' => 'Commission', 'type' => 'agent_commission', 'dataset' => 'sales', 'aggregate' => 'sum', 'metric_field' => 'net_amount',
        'date_range' => 'this_month', 'width' => 12,
        'options' => ['team_target' => 800000, 'lead_tag' => 'Team lead', 'tiers' => [[700000, 0.4], [800000, 0.5], [900000, 0.6], [1000000, 0.7]]]];

    /** All Callgear agents together against the commission tiers: achieved, left to the next tier, next rate. */
    private const GROUP_SPEC = ['title' => 'Group target and commission', 'type' => 'agent_group_target', 'dataset' => 'sales', 'aggregate' => 'sum', 'metric_field' => 'net_amount',
        'date_range' => 'this_month', 'width' => 12,
        'options' => ['tiers' => [[700000, 0.4], [800000, 0.5], [900000, 0.6], [1000000, 0.7]]]];

    /** Each agent's revenue against her equal share of every group tier (700k / agents at 0.4% ... 1M / agents at 0.7%). */
    private const TIER_REVENUE_SPEC = ['title' => 'Revenue vs group tiers (equal share)', 'type' => 'agent_tier_revenue', 'dataset' => 'sales', 'aggregate' => 'sum', 'metric_field' => 'net_amount',
        'date_range' => 'this_month', 'width' => 12,
        'options' => ['tiers' => [[700000, 0.4], [800000, 0.5], [900000, 0.6], [1000000, 0.7]]]];

    /** Calls per agent split by the result tag they put on them in CallGear. */
    private const TAGS_SPEC = ['title' => 'Call results by tag', 'type' => 'agent_tags', 'dataset' => 'calls', 'aggregate' => 'count', 'date_range' => 'this_month', 'width' => 12];

    /** Different clients on each agent's calls, and what they bought (v77, Nayan 2026-10-15). */
    public const CLIENTS_SPEC = ['title' => 'Clients attended', 'type' => 'agent_clients', 'dataset' => 'calls', 'aggregate' => 'count', 'date_range' => 'this_month', 'width' => 12];

    /** Appointments each agent booked today, for the same day (current) and for upcoming days (future) (v81, Nayan 2026-10-26). */
    public const BOOKINGS_SPLIT_SPEC = ['title' => 'Current and future bookings', 'type' => 'agent_bookings', 'dataset' => 'appointments', 'aggregate' => 'count',
        'date_range' => 'today', 'width' => 12, 'options' => ['credit' => 'booked_by']];

    /** Calls per branch: the branch comes from the CallGear site, else the home branch of the client on the call. */
    public const BRANCH_SPEC = ['title' => 'Calls by branch', 'type' => 'hbar', 'dataset' => 'calls', 'aggregate' => 'count', 'group_by' => 'branch',
        'date_range' => 'this_month', 'width' => 12, 'options' => ['color' => 'info']];

    /**
     * Widgets added to existing dashboards by later versions. Each is added once, ever: a widget the client
     * deleted, renamed or edited (roles, options, targets) is left exactly as they set it on every later update.
     */
    private function newWidgets(): array
    {
        return [
            // Shipped up to v75 (already on the live dashboard):
            self::REVENUE => fn (Dashboard $d) => $this->addAfter($d, 'Agent scorecard (who is high or low)', ['title' => self::REVENUE, 'width' => 12] + self::REVENUE_SPEC),
            self::BOOKINGS => fn (Dashboard $d) => $this->addAfter($d, self::REVENUE, ['title' => self::BOOKINGS, 'type' => 'hbar', 'dataset' => 'appointments', 'aggregate' => 'count',
                'group_by' => 'employee', 'date_range' => 'this_month', 'options' => self::BOOKINGS_OPTIONS, 'width' => 12]),
            self::COMMISSION_SPEC['title'] => fn (Dashboard $d) => $this->addAfter($d, self::REVENUE, self::COMMISSION_SPEC),
            self::GROUP_SPEC['title'] => fn (Dashboard $d) => $this->addAfter($d, self::REVENUE, self::GROUP_SPEC),
            self::TIER_REVENUE_SPEC['title'] => fn (Dashboard $d) => $this->addAfter($d, self::GROUP_SPEC['title'], self::TIER_REVENUE_SPEC),
            self::TAGS_SPEC['title'] => fn (Dashboard $d) => $this->addAfter($d, 'Talk minutes per day vs target (120)', self::TAGS_SPEC),
            self::BRANCH_SPEC['title'] => fn (Dashboard $d) => $this->addAfter($d, self::TAGS_SPEC['title'], self::BRANCH_SPEC),
            // New widgets go here; they are added on the next update and never touched again.
            self::CLIENTS_SPEC['title'] => fn (Dashboard $d) => $this->addAfter($d, 'Agent scorecard (who is high or low)', self::CLIENTS_SPEC),
            self::BOOKINGS_SPLIT_SPEC['title'] => fn (Dashboard $d) => $this->addAfter($d, self::CLIENTS_SPEC['title'], self::BOOKINGS_SPLIT_SPEC),
        ];
    }

    /** How many entries at the top of newWidgets() the live site already had at v75. */
    private const ON_LIVE_AT_V75 = 7;

    /** Settings key listing the widgets already added to the existing dashboard. */
    public const ADDED_KEY = 'seeded.callgear_widgets';

    private function addNewWidgets(Dashboard $d): void
    {
        $added = json_decode((string) Setting::get(self::ADDED_KEY, ''), true);
        if (! is_array($added)) {
            // First run of this logic: the live site already had the v75 widgets, so they count as added
            // (widgets the client removed do not come back); only later ones are added.
            $added = array_slice(array_keys($this->newWidgets()), 0, self::ON_LIVE_AT_V75);
        }
        foreach ($this->newWidgets() as $title => $add) {
            if (! in_array($title, $added, true)) {
                $add($d);
                $added[] = $title;
            }
        }
        Setting::put(self::ADDED_KEY, json_encode(array_values($added)));
    }

    private function addAfter(Dashboard $d, string $afterTitle, array $spec): void
    {
        if ($d->widgets()->where('title', $spec['title'])->exists()) {
            return;
        }
        $after = $d->widgets()->where('title', $afterTitle)->max('position') ?? $d->widgets()->max('position') ?? 0;
        $d->widgets()->where('position', '>', $after)->increment('position');
        $d->widgets()->create($spec + ['filters' => [], 'position' => $after + 1]);
    }
}
