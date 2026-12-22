<?php

namespace Tests\Feature\Security;

use App\Models\Organization\Organization;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesIntakeQueueItems;

class ExtensionResearchTenancyTest extends TestCase
{
    use CreatesIntakeQueueItems;
    use RefreshDatabase;

    public static function senders(): array
    {
        return ['own organization' => [true, 200], 'other organization' => [false, 403]];
    }

    #[DataProvider('senders')]
    public function test_extension_research_is_only_accepted_from_the_items_own_organization(bool $own, int $status): void
    {
        Event::fake();
        $this->setUpIntakeQueueTestFixtures();
        $item = $this->createReadyQueueItem(['enriched_data' => []]);
        $sender = $own ? $this->testUser : User::factory()->withPersonalTeam()->create(['organization_id' => Organization::factory()->create()->id]);

        $this->actingAs($sender, 'sanctum')
            ->postJson(route('api.intake-queue.extension-research', $item), ['listings' => [['title' => 'Printer', 'price_numeric' => 10]]])
            ->assertStatus($status);

        $this->assertSame($own, isset($item->fresh()->enriched_data['research_data']));
    }
}
