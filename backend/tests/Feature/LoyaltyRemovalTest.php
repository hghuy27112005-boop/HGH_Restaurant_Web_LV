<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CustomerChatbotTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class LoyaltyRemovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_and_user_model_no_longer_expose_points_or_membership(): void
    {
        $this->assertFalse(Schema::hasTable('points'));
        $this->assertFalse(Schema::hasColumn('users', 'points'));
        $this->assertFalse(Schema::hasColumn('users', 'membership'));
        $this->assertFalse(Schema::hasColumn('statistics', 'total_points'));
        $this->assertFalse(Schema::hasColumn('admin_dish_suggestions', 'award_paid_at'));
        $this->assertFalse(method_exists(User::class, 'incrementPoints'));
        $this->assertFalse(method_exists(User::class, 'updateMembership'));
    }

    public function test_chatbot_does_not_offer_a_removed_points_lookup_tool(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(CustomerChatbotTools::class)->invoke(
            'get_my_points',
            [],
            User::factory()->create(),
        );
    }
}
