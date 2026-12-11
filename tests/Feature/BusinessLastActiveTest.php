<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessSetting;
use App\Models\BusinessUser;
use App\Models\Expert;
use App\Models\Role;
use App\Models\User;
use App\Services\BusinessActivityService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessLastActiveTest extends TestCase
{
    use DatabaseTransactions;

    private function createBusinessEnvironment(): array
    {
        $category = new BusinessCategory();
        $category->forceFill([
            'name'   => 'Activity Cat ' . uniqid(),
            'slug'   => 'activity-cat-' . uniqid(),
            'status' => 'active',
        ])->save();

        $owner = User::create([
            'first_name'        => 'Owner',
            'last_name'         => 'Active',
            'email'             => 'active_owner_' . uniqid() . '@example.com',
            'contact'           => '98' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'Business',
            'is_contact_verify' => true,
            'status'            => 'active',
        ]);

        $business = new Business();
        $business->forceFill([
            'name'                 => 'Active Business',
            'slug'                 => 'active-biz-' . uniqid(),
            'owner_id'             => $owner->id,
            'business_type'        => 'Product',
            'business_category_id' => $category->id,
            'city_id'              => 1,
            'state_id'             => 1,
            'address'              => '123 Activity Lane',
            'area'                 => 'Central',
            'pincode'              => '395001',
            'contact'              => '99' . rand(10000000, 99999999),
            'is_contact_verify'    => true,
            'status'               => 'active',
        ])->save();

        $owner->business_id = $business->id;
        $owner->save();

        BusinessSetting::create([
            'business_id' => $business->id,
            'credit'      => 100,
        ]);

        return [$business, $owner];
    }

    public function test_business_middleware_sets_last_active_at_and_throttles_for_30_minutes(): void
    {
        $this->travelTo(now()->startOfMinute());
        [$business, $owner] = $this->createBusinessEnvironment();
        $originalUpdatedAt = $business->updated_at->toDateTimeString();

        Cache::put('home_top_rated_businesses', ['cached'], 60);
        $this->assertNull($business->fresh()->last_active_at);

        // 1. First Business Manager request updates last_active_at
        $t0 = now()->copy();
        $this->actingAs($owner, 'web')
            ->get(route('business.dashboard'))
            ->assertStatus(200);

        $business->refresh();
        $this->assertNotNull($business->last_active_at);
        $this->assertEquals($t0->toDateTimeString(), $business->last_active_at->toDateTimeString());
        // Should not mutate updated_at or clear unrelated home cache
        $this->assertEquals($originalUpdatedAt, $business->updated_at->toDateTimeString());
        $this->assertTrue(Cache::has('home_top_rated_businesses'));

        // 2. Subsequent request 10 minutes later (same session) does NOT update DB
        $this->travel(10)->minutes();
        $this->actingAs($owner, 'web')
            ->get(route('business.dashboard'))
            ->assertStatus(200);
        $this->assertEquals($t0->toDateTimeString(), $business->fresh()->last_active_at->toDateTimeString());

        // 3. Another user/guard (POS) hitting the same business within 30 mins also skips DB update
        $this->flushSession();
        $this->actingAs($owner, 'pos')
            ->get(route('pos.dashboard'))
            ->assertStatus(200);
        $this->assertEquals($t0->toDateTimeString(), $business->fresh()->last_active_at->toDateTimeString());

        // 4. After 31 minutes, Business activity updates last_active_at again
        $this->travel(21)->minutes(); // total 31 mins from t0
        $t1 = now()->copy();
        $this->actingAs($owner, 'web')
            ->get(route('business.dashboard'))
            ->assertStatus(200);
        $this->assertEquals($t1->toDateTimeString(), $business->fresh()->last_active_at->toDateTimeString());
    }

    public function test_pos_and_expert_middlewares_update_business_last_active_at(): void
    {
        $this->travelTo(now()->startOfMinute());
        [$business, $owner] = $this->createBusinessEnvironment();

        // POS request updates when cache is cold
        $t0 = now()->copy();
        $this->actingAs($owner, 'pos')
            ->get(route('pos.dashboard'))
            ->assertStatus(200);
        $this->assertEquals($t0->toDateTimeString(), $business->fresh()->last_active_at->toDateTimeString());

        // Expert request 31 minutes later updates last_active_at
        $this->travel(31)->minutes();
        $expertUser = User::create([
            'first_name'        => 'Doc',
            'last_name'         => 'One',
            'email'             => 'expert_user_' . uniqid() . '@example.com',
            'contact'           => '97' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'User',
            'is_contact_verify' => true,
            'status'            => 'active',
        ]);

        $expert = new Expert();
        $expert->forceFill([
            'business_id' => $business->id,
            'user_id'     => $expertUser->id,
            'title'       => 'Consultant',
            'slug'        => 'consultant-' . uniqid(),
            'status'      => 'active',
        ])->save();

        $t1 = now()->copy();
        $this->actingAs($expert, 'expert')
            ->get(route('expert.dashboard'))
            ->assertStatus(200);

        $this->assertEquals($t1->toDateTimeString(), $business->fresh()->last_active_at->toDateTimeString());
    }

    public function test_staff_user_updates_business_last_active_at(): void
    {
        $this->travelTo(now()->startOfMinute());
        [$business] = $this->createBusinessEnvironment();

        $role = Role::create([
            'business_id' => $business->id,
            'name'        => 'Manager',
            'permissions' => ['business_access' => true],
        ]);

        $staff = User::create([
            'first_name'        => 'Staff',
            'last_name'         => 'Member',
            'email'             => 'staff_active_' . uniqid() . '@example.com',
            'contact'           => '96' . rand(10000000, 99999999),
            'password'          => bcrypt('password'),
            'role'              => 'User',
            'business_id'       => $business->id,
            'is_contact_verify' => true,
            'status'            => 'active',
        ]);

        BusinessUser::create([
            'business_id' => $business->id,
            'user_id'     => $staff->id,
            'role_id'     => $role->id,
        ]);

        $t0 = now()->copy();
        $this->actingAs($staff, 'web')
            ->get(route('business.dashboard'))
            ->assertStatus(200);

        $this->assertEquals($t0->toDateTimeString(), $business->fresh()->last_active_at->toDateTimeString());
    }

    public function test_service_skips_db_update_when_session_throttle_is_active(): void
    {
        [$business] = $this->createBusinessEnvironment();
        $service = app(BusinessActivityService::class);

        $this->assertTrue($service->touch($business->id));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertFalse($service->touch($business->id));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(0, $queries);
    }

    public function test_admin_can_view_last_active_business_date_time(): void
    {
        [$business] = $this->createBusinessEnvironment();
        $activeAt = now()->subMinutes(5)->startOfMinute();
        DB::table('businesses')->where('id', $business->id)->update(['last_active_at' => $activeAt]);

        $admin = Admin::create([
            'first_name' => 'Super',
            'last_name'  => 'Admin',
            'email'      => 'admin_active_' . uniqid() . '@example.com',
            'contact'    => '95' . rand(10000000, 99999999),
            'password'   => bcrypt('password'),
            'role'       => 'admin',
        ]);

        // 1. Admin show endpoint returns formatted last active date/time
        $showRes = $this->actingAs($admin, 'admin')->getJson(route('admin.business.show', $business->id));
        $showRes->assertStatus(200)->assertJson(['success' => true]);
        $this->assertStringContainsString($activeAt->format('d M Y, h:i A'), $showRes->json('data.last_active_formatted'));

        // 2. Admin index DataTables endpoint returns last_active_at column
        $indexRes = $this->actingAs($admin, 'admin')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('admin.business.index'));
        $indexRes->assertStatus(200);
        $row = collect($indexRes->json('data'))->firstWhere('id', $business->id);
        $this->assertNotNull($row);
        $this->assertStringContainsString($activeAt->format('d M Y, h:i A'), $row['last_active_at']);

        // 3. Admin edit view displays Last Active timestamp
        $editRes = $this->actingAs($admin, 'admin')->get(route('admin.business.edit', $business->id));
        $editRes->assertStatus(200);
        $editRes->assertSee('Last Active:');
        $editRes->assertSee($activeAt->format('d M Y, h:i A'));
    }
}
