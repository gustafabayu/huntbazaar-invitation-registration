<?php

namespace Tests\Feature;

use App\Actions\Invitations\CreateInvitation;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Registration;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminInvitationListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        config([
            'huntbazaar.deadline.override_at' => now()->addMonth()->toIso8601String(),
            'huntbazaar.deadline.technical_test_received_at' => '2026-11-15T10:31:27+07:00',
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'huntbazaar.invitation.path' => 'invitation',
            'huntbazaar.event.name' => 'HUNTBAZAAR',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);

        $this->seed([
            InvitationStatusSeeder::class,
            EmailDeliveryStatusSeeder::class,
            RoleSeeder::class,
            UserStatusSeeder::class,
            GenderOptionSeeder::class,
        ]);
    }

    public function test_admin_can_view_invitation_list_with_status_and_registration_code(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        $builder = app(CreateInvitation::class);
        $firstIssued = $builder->handle('First@Example.com', $admin);
        $secondIssued = $builder->handle('Second@Example.com', $admin);

        $first = Invitation::where('email_normalized', 'first@example.com')->sole();
        $second = Invitation::where('email_normalized', 'second@example.com')->sole();

        $sentAt = CarbonImmutable::parse('2026-12-16 08:00:00', config('app.timezone'));
        $accessedAt = CarbonImmutable::parse('2026-12-16 09:00:00', config('app.timezone'));
        $registeredAt = CarbonImmutable::parse('2026-12-16 10:00:00', config('app.timezone'));

        $first->forceFill([
            'status_id' => $this->statusId('OPENED'),
            'first_sent_at' => $sentAt,
            'last_sent_at' => $sentAt,
            'first_accessed_at' => $accessedAt,
        ])->save();

        $second->forceFill([
            'status_id' => $this->statusId('REGISTERED'),
            'first_sent_at' => $sentAt,
            'last_sent_at' => $sentAt,
            'first_accessed_at' => $accessedAt,
            'registered_at' => $registeredAt,
        ])->save();

        Registration::create([
            'invitation_id' => $second->id,
            'registration_code' => 'HBZ-REG-001',
            'full_name' => 'Second Invitee',
            'birth_date' => '2000-01-01',
            'gender_option_id' => GenderOption::where('code', 'MALE')->value('id'),
            'registered_at' => $registeredAt,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.invitations.index'));

        $response->assertOk()
            ->assertSee('Invitation List')
            ->assertSee('First@Example.com')
            ->assertSee('Second@Example.com')
            ->assertSee('Dibuka')
            ->assertSee('Terdaftar')
            ->assertSee($sentAt->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
            ->assertSee($accessedAt->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
            ->assertSee($registeredAt->copy()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'))
            ->assertSee('HBZ-REG-001')
            ->assertSee('Not available')
            ->assertSee(route('admin.invitations.show', $first), false)
            ->assertSee(route('admin.invitations.show', $second), false)
            ->assertDontSee($firstIssued->rawToken)
            ->assertDontSee($firstIssued->token->token_hash)
            ->assertDontSee($secondIssued->rawToken)
            ->assertDontSee($secondIssued->token->token_hash)
            ->assertDontSee('token_hash');
    }

    public function test_status_is_displayed_from_the_lookup_relationship(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);

        InvitationStatus::where('code', 'PENDING_SEND')->update(['label' => 'Awaiting send']);

        $response = $this->actingAs($admin)->get(route('admin.invitations.index'));

        $response->assertOk()
            ->assertSee('Awaiting send')
            ->assertDontSee('Menunggu dikirim');

        $this->assertFalse(Schema::hasColumn('invitations', 'status'));
        $this->assertSame('PENDING_SEND', Invitation::sole()->status->code);
    }

    public function test_empty_invitation_list_shows_next_action(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');

        $response = $this->actingAs($admin)->get(route('admin.invitations.index'));

        $response->assertOk()
            ->assertSee('No invitations yet.')
            ->assertSee(route('admin.dashboard'), false)
            ->assertDontSee('<table', false);
    }

    public function test_dashboard_links_to_invitation_list_and_detail_links_back(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);
        $invitation = Invitation::sole();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee(route('admin.invitations.index'), false);

        $this->actingAs($admin)
            ->get(route('admin.invitations.show', $invitation))
            ->assertOk()
            ->assertSee(route('admin.invitations.index'), false);
    }

    public function test_guest_cannot_view_invitation_list(): void
    {
        $response = $this->get(route('admin.invitations.index'));

        $response->assertRedirect(route('admin.login'));
    }

    public function test_invitee_cannot_view_invitation_list(): void
    {
        $invitee = $this->createUser('INVITEE', 'ACTIVE', 'invitee@example.com');

        $response = $this->actingAs($invitee)->get(route('admin.invitations.index'));

        $response->assertStatus(403);
    }

    public function test_sql_injection_style_query_params_do_not_cause_errors_or_drop_tables(): void
    {
        $admin = $this->createUser('ADMIN', 'ACTIVE', 'admin@example.com');
        app(CreateInvitation::class)->handle('Invitee@Example.com', $admin);

        $response = $this->actingAs($admin)->get(route('admin.invitations.index', [
            'email' => "' OR 1=1 --",
            'status' => "'; DROP TABLE invitations; --",
        ]));

        $response->assertOk();
        $this->assertSame(1, Invitation::count());
        $this->assertTrue(Schema::hasTable('invitations'));
    }

    private function statusId(string $code): int
    {
        return (int) InvitationStatus::where('code', $code)->value('id');
    }

    private function createUser(string $roleCode, string $statusCode, string $email): User
    {
        $role = Role::where('code', $roleCode)->firstOrFail();
        $status = UserStatus::where('code', $statusCode)->firstOrFail();

        $user = new User([
            'name' => $roleCode === 'ADMIN' ? 'Admin User' : 'Invitee User',
            'email' => $email,
            'email_normalized' => strtolower($email),
            'password' => 'password123',
            'role_id' => $role->id,
            'status_id' => $status->id,
        ]);
        $user->save();

        return $user;
    }
}
