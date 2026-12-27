<?php

namespace Tests\Feature;

use App\Enums\Status;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoanPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $owner;
    private User $member;
    private Group $group;
    private string $cycleId;
    private string $rateId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createUser('840000001');
        DB::table('user_roles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $this->admin->id,
            'role_id' => $this->role('admin', $this->admin)->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->owner = $this->createUser('840000002');
        $this->member = $this->createUser('840000003');
        $this->group = Group::create([
            'name' => 'Grupo',
            'join_code' => 'ABCD1234',
            'owner_id' => $this->owner->id,
            'status' => Status::ACTIVE->value,
        ]);
        $this->cycleId = (string) Str::uuid();
        DB::table('group_cycles')->insert([
            'id' => $this->cycleId,
            'group_id' => $this->group->id,
            'trace_id' => $this->owner->id,
            'contribution_amount' => 100,
            'status' => Status::ACTIVE->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $memberRole = $this->role('member', $this->owner);

        $modeId = (string) Str::uuid();
        DB::table('interest_modes')->insert([
            'id' => $modeId, 'code' => 'M', 'name' => 'Mensal', 'status' => Status::ACTIVE->value,
            'trace_id' => $this->owner->id, 'trace_update_id' => $this->owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->rateId = (string) Str::uuid();
        DB::table('interest_rates')->insert([
            'id' => $this->rateId, 'group_id' => $this->group->id, 'role_id' => $memberRole->id,
            'group_cycle_id' => $this->cycleId, 'interest_mode_id' => $modeId, 'trace_id' => $this->owner->id,
            'fee' => 10, 'status' => Status::ACTIVE->value, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_loan_and_payment_ids_are_uuids(): void
    {
        $this->joinMember();
        $this->addSaving(1000);

        $loanId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/loans', $this->loanPayload(500))
            ->assertCreated()
            ->json('data.id');

        $this->assertTrue(Str::isUuid($loanId));
        $this->assertDatabaseHas('loans', ['id' => $loanId]);

        $this->actingAs($this->member, 'sanctum')
            ->getJson('/api/loans')
            ->assertOk()
            ->assertJsonPath('data.0.id', $loanId);

        $this->actingAs($this->member, 'sanctum')
            ->getJson("/api/loans/{$loanId}/remaining")
            ->assertOk()
            ->assertJsonPath('remaining', 500);

        $paymentId = $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/loans/{$loanId}/payments", $this->paymentPayload(200, 50))
            ->assertCreated()
            ->json('data.id');

        $this->assertTrue(Str::isUuid($paymentId));
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'loan_id' => $loanId]);
    }

    public function test_loan_status_follows_payments(): void
    {
        $this->joinMember();
        $this->addSaving(1000);
        $loanId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/loans', $this->loanPayload(500))
            ->json('data.id');

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/loans/{$loanId}/payments", $this->paymentPayload(500, 50))
            ->assertCreated();

        $this->assertDatabaseHas('loans', ['id' => $loanId, 'status' => '0']);
        $this->actingAs($this->member, 'sanctum')
            ->getJson('/api/loans.topay')
            ->assertJsonCount(0, 'data');

        // Pago o primeiro, o membro volta a ser elegível.
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/loans', $this->loanPayload(300))
            ->assertCreated();

        $paymentId = DB::table('payments')->where('loan_id', $loanId)->value('id');
        $this->actingAs($this->owner, 'sanctum')
            ->deleteJson("/api/payments/{$paymentId}")
            ->assertNoContent();

        $this->assertDatabaseHas('loans', ['id' => $loanId, 'status' => '1']);
    }

    public function test_invalid_payments_are_rejected(): void
    {
        $this->joinMember();
        $this->addSaving(1000);
        $loanId = $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/loans', $this->loanPayload(500))
            ->json('data.id');

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/loans/{$loanId}/payments", $this->paymentPayload(600, 60))
            ->assertStatus(422);

        $this->actingAs($this->owner, 'sanctum')
            ->postJson("/api/loans/{$loanId}/payments", $this->paymentPayload(500, 0))
            ->assertStatus(422)
            ->assertJsonPath('message', 'O juro mínimo para este pagamento é 50.00.');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_ineligible_loan_returns_422_and_numeric_status_is_accepted(): void
    {
        $this->joinMember();
        $this->addSaving(100);

        // O dashboard envia o estado como número.
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/loans', ['status' => 1] + $this->loanPayload(500))
            ->assertStatus(422);

        $this->assertDatabaseCount('loans', 0);
    }

    public function test_join_request_gets_active_cycle_and_is_processed(): void
    {
        $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/user.requests.create', ['jcod' => 'abcd1234'])
            ->assertCreated();

        $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/user.requests.create', ['jcod' => 'ABCD1234'])
            ->assertStatus(422);

        $request = DB::table('user_join_requests')->where('user_id', $this->member->id)->first();
        $this->assertSame($this->cycleId, $request->group_cycle_id);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/user.requests.update', [
                'id' => $request->id,
                'stus' => Status::APPROVED->value,
                'aby' => $this->admin->id,
            ])
            ->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/group.users.create')
            ->assertCreated()
            ->assertJsonPath('data.processed', 1)
            ->assertJsonPath('data.error', 0);

        $this->assertDatabaseHas('group_users', ['user_id' => $this->member->id, 'group_id' => $this->group->id]);

        $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/user.requests.create', ['jcod' => 'ABCD1234'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Já pertence a este grupo.');
    }

    public function test_login_failure_is_401_and_token_uses_configured_ttl(): void
    {
        $this->postJson('/api/users.auth', ['primaryphone' => '840000003', 'pin' => '0000'])
            ->assertUnauthorized();

        config(['sanctum.token_ttl_minutes' => 120]);
        $this->postJson('/api/users.auth', ['primaryphone' => '840000003', 'pin' => '1234'])
            ->assertCreated();

        $expiresAt = DB::table('personal_access_tokens')->where('tokenable_id', $this->member->id)->value('expires_at');
        $this->assertEqualsWithDelta(120, now()->diffInMinutes($expiresAt), 1);
    }

    public function test_admin_updates_user_with_dashboard_fields(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/users/{$this->member->id}", ['name' => 'Ana Maria Silva', 'phone_number' => '850000009'])
            ->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $this->member->id,
            'first_name' => 'Ana',
            'last_name' => 'Maria Silva',
            'primary_phone' => '850000009',
        ]);
    }

    public function test_users_for_saving_are_listed_once_and_scoped(): void
    {
        $this->joinMember();
        $otherOwner = $this->createUser('840000004');
        $otherGroup = Group::create([
            'name' => 'Outro grupo',
            'join_code' => 'WXYZ9876',
            'owner_id' => $otherOwner->id,
            'status' => Status::ACTIVE->value,
        ]);
        $otherCycleId = (string) Str::uuid();
        DB::table('group_cycles')->insert([
            'id' => $otherCycleId, 'group_id' => $otherGroup->id, 'trace_id' => $otherOwner->id,
            'contribution_amount' => 100, 'status' => Status::ACTIVE->value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('group_users')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'group_id' => $otherGroup->id,
            'role_id' => $this->role('member', $otherOwner)->id,
            'group_cycle_id' => $otherCycleId,
            'trace_id' => $otherOwner->id,
            'status' => Status::ACTIVE->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Membro de dois grupos aparece uma única vez.
        $ids = $this->actingAs($this->admin, 'sanctum')->getJson('/api/users.savings')->assertOk()->json('data.*.id');
        $this->assertSame([$this->member->id], $ids);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/users.savings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->member->id);

        $this->actingAs($this->member, 'sanctum')
            ->getJson('/api/users.savings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->member->id);
    }

    private function createUser(string $phone): User
    {
        $id = (string) Str::uuid();

        return User::create([
            'id' => $id,
            'first_name' => 'Test',
            'last_name' => 'User',
            'primary_phone' => $phone,
            'pin' => bcrypt('1234'),
            'trace_id' => $id,
            'status' => Status::ACTIVE->value,
        ]);
    }

    private function role(string $name, User $traceUser): Role
    {
        return Role::firstOrCreate(
            ['name' => $name],
            ['description' => $name, 'status' => Status::ACTIVE->value, 'trace_id' => $traceUser->id]
        );
    }

    private function joinMember(): void
    {
        DB::table('group_users')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'group_id' => $this->group->id,
            'role_id' => $this->role('member', $this->owner)->id,
            'group_cycle_id' => $this->cycleId,
            'trace_id' => $this->owner->id,
            'status' => Status::ACTIVE->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addSaving(float $amount): void
    {
        DB::table('savings')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $this->member->id,
            'group_id' => $this->group->id,
            'wallet_code' => 'WALLET',
            'group_cycle_id' => $this->cycleId,
            'trace_id' => $this->owner->id,
            'amount' => $amount,
            'social_amount' => 0,
            'phone_number' => $this->member->primary_phone,
            'status' => Status::ACTIVE->value,
            'saving_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function loanPayload(float $amount): array
    {
        return [
            'user_id' => $this->member->id,
            'group_id' => $this->group->id,
            'group_cycle_id' => $this->cycleId,
            'interest_rate_id' => $this->rateId,
            'amount' => $amount,
            'phone_number' => $this->member->primary_phone,
            'type' => 'GM',
            'payment_date' => now()->addMonth()->toDateString(),
            'status' => '1',
        ];
    }

    private function paymentPayload(float $amount, float $interest): array
    {
        return [
            'user_id' => $this->member->id,
            'group_id' => $this->group->id,
            'group_cycle_id' => $this->cycleId,
            'wallet_code' => 'WALLET',
            'phone_number' => $this->member->primary_phone,
            'amount' => $amount,
            'interest' => $interest,
            'transaction_reference' => 'TX-' . Str::random(8),
        ];
    }
}
