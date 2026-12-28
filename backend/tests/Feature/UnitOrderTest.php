<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\Building;
use App\Models\BuildingActivity;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Floor;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * The default «by unit» order of the lists and reports: the building first, then the unit number in
 * natural order (2 before 10 before 101), with rows that have no unit (a building-level reservation)
 * last. Picking a unit header / `sort=unit` asks for the same order (forward or reversed).
 */
class UnitOrderTest extends TestCase
{
    private User $admin;

    private string $token;

    private static int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-03-15 10:00:00'));

        $role = Role::create(['name' => 'admin', 'is_admin' => true]);
        foreach (Permission::all() as $permission) {
            RolePermission::firstOrCreate(['role_id' => $role->id, 'permission' => $permission]);
        }

        $this->admin = User::create([
            'name' => 'Admin',
            'username' => 'admin',
            'password' => bcrypt('password123'),
            'role_id' => $role->id,
            'status' => 'active',
            'lock_version' => 0,
        ]);

        $this->token = $this->postJson('/api/v1/auth/login', [
            'login' => 'admin',
            'password' => 'password123',
        ])->json('data.token');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    private function building(string $name): Building
    {
        $building = Building::create([
            'name' => $name,
            'number' => 'B'.++self::$sequence,
            'type' => 'building',
            'area' => 1000,
            'floors_count' => 3,
            'has_basement' => false,
        ]);
        BuildingActivity::create(['building_id' => $building->id, 'activity' => 'residential']);

        return $building;
    }

    private function unit(Building $building, string $name): Unit
    {
        $floor = Floor::firstOrCreate(
            ['building_id' => $building->id, 'floor_number' => 1],
            ['display_name' => 'الأول', 'units_count' => 0]
        );

        return Unit::create([
            'building_id' => $building->id,
            'floor_id' => $floor->id,
            'name' => $name,
            'type' => 'apartment',
            'activity' => 'residential',
            'purpose' => 'both',
            'area' => 100,
            'price_per_meter' => 5000,
            'is_sellable' => true,
            'status' => 'available',
        ]);
    }

    private function client(): Client
    {
        return Client::create([
            'name' => 'Client '.++self::$sequence,
            'phone' => '+201000000'.random_int(100, 999),
        ]);
    }

    private function contract(Unit $unit, string $amount = '10000'): Contract
    {
        $id = $this->withHeaders($this->headers())
            ->postJson('/api/v1/admin/contracts', [
                'type' => 'sale',
                'client_id' => $this->client()->id,
                'unit_id' => $unit->id,
                'contract_date' => '2026-02-01',
                'agreed_down_payment' => 0,
                'schedule' => [['due_date' => '2026-03-01', 'amount' => (int) $amount]],
                'total_price' => (int) $amount,
            ])
            ->assertStatus(201)
            ->json('data.id');

        return Contract::findOrFail($id);
    }

    public function test_the_units_list_orders_by_building_then_unit_number_naturally(): void
    {
        // Created out of order on purpose: the list must not follow creation or the raw string.
        $b = $this->building('B');
        foreach (['101', '20', '2'] as $name) {
            $this->unit($b, $name);
        }
        $a = $this->building('A');
        foreach (['10', '2'] as $name) {
            $this->unit($a, $name);
        }

        $rows = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/units?per_page=50')
            ->assertOk()
            ->json('data');

        $this->assertSame(
            [['A', '2'], ['A', '10'], ['B', '2'], ['B', '20'], ['B', '101']],
            array_map(fn (array $row) => [$row['building_name'], $row['name']], $rows)
        );

        // Reversed with the header click (`sort=name&dir=desc`).
        $desc = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/units?per_page=50&sort=name&dir=desc')
            ->assertOk()
            ->json('data');
        $this->assertSame(['101', '20', '2'], array_column(array_slice($desc, 0, 3), 'name'));
    }

    public function test_contracts_reservations_receipts_and_installments_order_by_unit_by_default(): void
    {
        $b = $this->building('B');
        $unitB1 = $this->unit($b, '1');
        $a = $this->building('A');
        $unitA10 = $this->unit($a, '10');
        $unitA2 = $this->unit($a, '2');

        // Contracts created B/1 → A/10 → A/2.
        $contractB1 = $this->contract($unitB1);
        $contractA10 = $this->contract($unitA10);
        $contractA2 = $this->contract($unitA2);

        $contracts = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/contracts?per_page=50')
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [['A', '2'], ['A', '10'], ['B', '1']],
            array_map(fn (array $row) => [$row['building_name'], $row['unit_name']], $contracts)
        );

        // A receipt on each contract, in the reverse order: A/10 → B/1 → A/2.
        foreach ([$contractA10, $contractB1, $contractA2] as $contract) {
            $installment = $contract->installments()->firstOrFail();
            $this->withHeaders($this->headers())
                ->postJson('/api/v1/admin/receipts', [
                    'contract_id' => $contract->id,
                    'paid_at' => '2026-03-10',
                    'installments' => [['installment_id' => $installment->id, 'amount' => 5000]],
                ])
                ->assertStatus(201);
        }

        $receipts = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/receipts?per_page=50')
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [['A', '2'], ['A', '10'], ['B', '1']],
            array_map(fn (array $row) => [$row['building_name'], $row['unit_name']], $receipts)
        );

        $installments = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/installments?per_page=50')
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [['A', '2'], ['A', '10'], ['B', '1']],
            array_map(fn (array $row) => [$row['building_name'], $row['unit_name']], $installments)
        );

        // Reservations: B/1 → A/10 → A/2 → building-level on A (no unit, so it sorts last in A).
        foreach ([$unitB1, $unitA10, $unitA2] as $unit) {
            Reservation::create([
                'client_id' => $this->client()->id,
                'building_id' => $unit->building_id,
                'unit_id' => $unit->id,
                'reservation_date' => '2026-03-01',
                'status' => 'active',
            ]);
        }
        Reservation::create([
            'client_id' => $this->client()->id,
            'building_id' => $a->id,
            'unit_id' => null,
            'reservation_date' => '2026-02-01',
            'status' => 'active',
        ]);

        $reservations = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/reservations?per_page=50')
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [['A', '2'], ['A', '10'], ['A', null], ['B', '1']],
            array_map(fn (array $row) => [$row['building_name'], $row['unit_name']], $reservations)
        );
    }

    public function test_the_reports_default_to_unit_order(): void
    {
        $b = $this->building('B');
        $unitB1 = $this->unit($b, '1');
        $a = $this->building('A');
        $unitA10 = $this->unit($a, '10');
        $unitA2 = $this->unit($a, '2');

        foreach ([$unitB1, $unitA10, $unitA2] as $unit) {
            $this->contract($unit);
        }

        $summary = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/reports/installments-summary?type=sale')
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [['A', '2'], ['A', '10'], ['B', '1']],
            array_map(fn (array $row) => [$row['building_name'], $row['unit_name']], $summary)
        );

        $overdue = $this->withHeaders($this->headers())
            ->getJson('/api/v1/admin/reports/due-overdue')
            ->assertOk()
            ->json('data');
        $this->assertSame(
            [['A', '2'], ['A', '10'], ['B', '1']],
            array_map(fn (array $row) => [$row['building_name'], $row['unit_name']], $overdue)
        );

        $statement = $this->withHeaders($this->headers())
            ->getJson("/api/v1/admin/reports/building-statement?building_id={$a->id}&from_date=2020-01-01&to_date=2030-01-01")
            ->assertOk()
            ->json('data.contracts');
        $this->assertSame(['2', '10'], array_column($statement, 'unit_name'));

        $units = $this->withHeaders($this->headers())
            ->getJson("/api/v1/admin/reports/unit-status?building_id={$a->id}")
            ->assertOk()
            ->json('data.units');
        $this->assertSame(['2', '10'], array_column($units, 'name'));
    }
}
