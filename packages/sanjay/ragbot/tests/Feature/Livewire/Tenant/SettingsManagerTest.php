<?php

namespace Sanjay\Ragbot\Tests\Feature\Livewire\Tenant;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Sanjay\Ragbot\Enums\LlmModel;
use Sanjay\Ragbot\Enums\LlmProvider;
use Sanjay\Ragbot\Enums\VectorStore;
use Sanjay\Ragbot\Livewire\Tenant\SettingsManager;
use Sanjay\Ragbot\Models\Project;
use Sanjay\Ragbot\Models\ProjectSetting;
use Sanjay\Ragbot\Tests\TestCase;

class SettingsManagerTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function test_it_validates_llm_model_matches_provider()
    {
        $project = Project::factory()->create();
        app()->instance('ragbot.project', $project);

        Livewire::test(SettingsManager::class)
            ->set('settings.llm_provider', LlmProvider::OpenAI->value)
            ->set('settings.llm_model', LlmModel::Claude35Sonnet->value)
            ->call('save')
            ->assertHasErrors(['settings.llm_model']);

        Livewire::test(SettingsManager::class)
            ->set('settings.llm_provider', LlmProvider::OpenAI->value)
            ->set('settings.llm_model', LlmModel::Gpt4o->value)
            ->call('save')
            ->assertHasNoErrors(['settings.llm_model']);
    }

    /** @test */
    public function test_it_allows_openai_embeddings_for_anthropic_provider()
    {
        $project = Project::factory()->create();
        app()->instance('ragbot.project', $project);

        Livewire::test(SettingsManager::class)
            ->set('settings.llm_provider', LlmProvider::Anthropic->value)
            ->set('settings.llm_model_for_embedding', LlmModel::TextEmbedding3Small->value)
            ->call('save')
            ->assertHasNoErrors(['settings.llm_model_for_embedding']);
    }

    public function test_save_llm_settings_asks_for_confirmation_before_locking_the_vector_store(): void
    {
        $project = $this->projectWithSettings();

        Livewire::test(SettingsManager::class)
            ->assertSet('isVectorStoreLocked', false)
            ->set('settings.vector_store', VectorStore::Custom->value)
            ->set('settings.vector_store_custom_name', 'pinecone')
            ->call('saveLlmSettings')
            ->assertHasNoErrors()
            ->assertSet('showVectorStoreConfirmation', true)
            ->assertSet('isVectorStoreLocked', false);

        $settings = $this->settingsFor($project);

        $this->assertNull($settings->vector_store_locked_at);
        $this->assertEquals(VectorStore::PgVector, $settings->vector_store);
    }

    public function test_confirming_saves_and_locks_the_chosen_vector_store(): void
    {
        $project = $this->projectWithSettings();

        Livewire::test(SettingsManager::class)
            ->set('settings.vector_store', VectorStore::Custom->value)
            ->set('settings.vector_store_custom_name', 'App\\Services\\PineconeStore')
            ->call('saveLlmSettings')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showVectorStoreConfirmation', false)
            ->assertSet('isVectorStoreLocked', true);

        $settings = $this->settingsFor($project);

        $this->assertEquals(VectorStore::Custom, $settings->vector_store);
        $this->assertSame('App\\Services\\PineconeStore', $settings->vector_store_custom_name);
        $this->assertTrue($settings->isVectorStoreLocked());
    }

    public function test_locked_vector_store_saves_without_confirmation_and_ignores_changes(): void
    {
        $project = $this->projectWithSettings(locked: true);

        Livewire::test(SettingsManager::class)
            ->assertSet('isVectorStoreLocked', true)
            ->set('settings.vector_store', VectorStore::Custom->value)
            ->set('settings.vector_store_custom_name', 'pinecone')
            ->set('settings.llm_model', LlmModel::Gpt4o->value)
            ->call('saveLlmSettings')
            ->assertHasNoErrors()
            ->assertSet('showVectorStoreConfirmation', false);

        $settings = $this->settingsFor($project);

        $this->assertEquals(VectorStore::PgVector, $settings->vector_store);
        $this->assertNull($settings->vector_store_custom_name);
        $this->assertSame(LlmModel::Gpt4o->value, $settings->llm_model);
    }

    public function test_mysql_vector_store_cannot_be_chosen(): void
    {
        $this->projectWithSettings();

        Livewire::test(SettingsManager::class)
            ->set('settings.vector_store', VectorStore::MySql->value)
            ->call('saveLlmSettings')
            ->assertHasErrors(['settings.vector_store'])
            ->assertSet('showVectorStoreConfirmation', false);
    }

    public function test_project_already_locked_to_mysql_can_still_save_settings(): void
    {
        $this->projectWithSettings(locked: true, vectorStore: VectorStore::MySql);

        Livewire::test(SettingsManager::class)
            ->call('saveLlmSettings')
            ->assertHasNoErrors();
    }

    public function test_custom_vector_store_requires_a_driver_name(): void
    {
        $this->projectWithSettings();

        Livewire::test(SettingsManager::class)
            ->set('settings.vector_store', VectorStore::Custom->value)
            ->set('settings.vector_store_custom_name', '')
            ->call('saveLlmSettings')
            ->assertHasErrors(['settings.vector_store_custom_name']);
    }

    public function test_saving_widget_settings_does_not_lock_the_vector_store(): void
    {
        $project = $this->projectWithSettings();

        Livewire::test(SettingsManager::class)
            ->set('settings.widget_title', 'Ask us anything')
            ->call('saveWidgetSettings')
            ->assertHasNoErrors()
            ->assertSet('isVectorStoreLocked', false);

        $settings = $this->settingsFor($project);

        $this->assertSame('Ask us anything', $settings->widget_title);
        $this->assertNull($settings->vector_store_locked_at);
    }

    public function test_anthropic_and_mysql_are_shown_as_disabled_options(): void
    {
        $this->projectWithSettings();

        Livewire::test(SettingsManager::class)
            ->set('activeTab', 'llm')
            ->assertSee('Anthropic (coming soon)')
            ->assertSee('Mysql (not available yet)')
            ->assertSee('Only OpenAI is available for now.');
    }

    /**
     * Create a project with valid settings and bind it as the current tenant.
     */
    protected function projectWithSettings(bool $locked = false, VectorStore $vectorStore = VectorStore::PgVector): Project
    {
        $project = Project::factory()->create();
        app()->instance('ragbot.project', $project);

        $factory = ProjectSetting::factory()->for($project);

        if ($locked) {
            $factory = $factory->vectorStoreLocked();
        }

        $factory->create(['vector_store' => $vectorStore->value]);

        return $project;
    }

    protected function settingsFor(Project $project): ProjectSetting
    {
        return ProjectSetting::withoutGlobalScope('project')
            ->where('project_id', $project->id)
            ->firstOrFail();
    }

    /** @test */
    public function test_it_validates_llm_provider_is_from_enum()
    {
        $project = Project::factory()->create();
        app()->instance('ragbot.project', $project);

        Livewire::test(SettingsManager::class)
            ->set('settings.llm_provider', 'invalid-provider')
            ->call('save')
            ->assertHasErrors(['settings.llm_provider']);
    }
}
