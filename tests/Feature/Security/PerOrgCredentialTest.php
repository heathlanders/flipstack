<?php

namespace Tests\Feature\Security;

use App\Models\Integration\IntegrationCredential;
use App\Models\Organization\Organization;
use App\Services\AI\PromptService;
use App\Services\EbayBrowseService;
use App\Services\EbaySearchResult;
use App\Services\EbaySoldListingsService;
use App\Services\GeminiProductResearch;
use App\Services\ProductIdentificationService;
use App\Services\ProductResearchOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesIntakeQueueItems;

/**
 * Credential-loading services use only the credential of the organization whose
 * work they do. No user is signed in here, as in queue jobs and console commands.
 */
class PerOrgCredentialTest extends TestCase
{
    use CreatesIntakeQueueItems, RefreshDatabase;

    protected Organization $otherOrg;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->setUpIntakeQueueTestFixtures();
        $this->otherOrg = Organization::factory()->create();
    }

    protected function credential(Organization $org, string $platform): void
    {
        IntegrationCredential::create([
            'organization_id' => $org->id,
            'platform' => $platform,
            'environment' => 'production',
            'is_active' => true,
            'client_id' => 'app-id',
            'client_secret' => "secret-{$org->id}",
        ]);
    }

    public static function services(): array
    {
        return [
            'identification' => [ProductIdentificationService::class, 'gemini'],
            'research' => [GeminiProductResearch::class, 'gemini'],
            'sold listings' => [EbaySoldListingsService::class, 'ebay'],
        ];
    }

    #[DataProvider('services')]
    public function test_service_only_uses_the_given_orgs_credential(string $class, string $platform): void
    {
        $this->credential($this->otherOrg, $platform);

        $service = app($class);
        $this->assertFalse($service->isAvailable(), 'unavailable until an org is set');
        $this->assertTrue($service->forOrganization($this->otherOrg->id)->isAvailable());
        $this->assertFalse($service->forOrganization($this->testOrganization->id)->isAvailable(), 'previous key dropped');
    }

    public function test_research_never_sends_another_orgs_key(): void
    {
        $this->credential($this->otherOrg, 'gemini');

        $this->researchItem();

        Http::assertNothingSent();
    }

    public function test_research_sends_its_own_orgs_key(): void
    {
        $this->credential($this->otherOrg, 'gemini');
        $this->credential($this->testOrganization, 'gemini');

        $this->researchItem();

        Http::assertSent(fn ($r) => $r->hasHeader('x-goog-api-key', "secret-{$this->testOrganization->id}"));
        Http::assertNotSent(fn ($r) => $r->hasHeader('x-goog-api-key', "secret-{$this->otherOrg->id}"));
    }

    public function test_prompt_test_never_uses_another_orgs_key(): void
    {
        $this->credential($this->otherOrg, 'gemini');

        $result = app(PromptService::class)->testPromptWithApi('Identify {{brand}}', [], $this->testOrganization->id);

        $this->assertFalse($result['success']);
        Http::assertNothingSent();
    }

    private function researchItem(): void
    {
        $this->mock(EbayBrowseService::class, function ($mock) {
            $mock->shouldReceive('isAvailable')->andReturn(true);
            $mock->shouldReceive('search')->andReturn(new EbaySearchResult([], []));
        });

        app(ProductResearchOrchestrator::class)->researchWithTwoStageProcess($this->createPendingQueueItem());
    }
}
