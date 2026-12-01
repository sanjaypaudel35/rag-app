<?php

namespace Sanjay\Ragbot\Livewire\Tenant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithFileUploads;
use Sanjay\Ragbot\Contracts\Repositories\ChatbotRepositoryInterface;
use Sanjay\Ragbot\Contracts\Repositories\ProjectRepositoryInterface;
use Sanjay\Ragbot\Enums\LlmProvider;
use Sanjay\Ragbot\Enums\VectorStore;
use Sanjay\Ragbot\Models\Chatbot;
use Sanjay\Ragbot\Models\Project;
use Sanjay\Ragbot\Models\ProjectSetting;
use Sanjay\Ragbot\Rules\ValidLlmModel;
use Sanjay\Ragbot\Services\Tenant\ProjectSettingsService;

class SettingsManager extends Component
{
    use WithFileUploads;

    public Project $project;

    public array $settings = [];

    public string $activeTab = 'project';

    // Project Name and Logo
    public string $projectName = '';

    public $projectLogo;

    public ?string $currentLogo = null;

    // Properties for inline chatbot settings
    public array $chatbotSettings = [];

    /**
     * Whether the vector store has been confirmed and can no longer be changed.
     */
    public bool $isVectorStoreLocked = false;

    /**
     * Whether the vector store confirmation modal is open.
     */
    public bool $showVectorStoreConfirmation = false;

    protected function rules(): array
    {
        $vectorStoreRule = Rule::enum(VectorStore::class);

        if (! $this->isVectorStoreLocked) {
            $vectorStoreRule->except(self::unavailableVectorStores());
        }

        return [
            'projectName' => ['required', 'string', 'max:255'],
            'projectLogo' => ['nullable', 'image', 'max:1024'], // 1MB Max

            'settings.llm_provider' => ['required', Rule::enum(LlmProvider::class)],
            'settings.llm_api_key' => ['nullable', 'string'],
            'settings.llm_model' => [
                'nullable',
                'string',
                new ValidLlmModel($this->settings['llm_provider'] ?? null),
            ],
            'settings.llm_model_for_embedding' => [
                'nullable',
                'string',
                new ValidLlmModel($this->settings['llm_provider'] ?? null, true),
            ],
            'settings.vector_store' => ['required', $vectorStoreRule],
            'settings.vector_store_custom_name' => ['nullable', 'string', 'required_if:settings.vector_store,custom'],
            'settings.widget_enabled' => ['required', 'boolean'],
            'settings.widget_color' => ['required', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'],
            'settings.widget_title' => ['required', 'string', 'max:100'],
            'settings.widget_logo' => ['nullable', 'string'],
            'settings.widget_position' => ['required', Rule::in(['left', 'right'])],
            'settings.widget_full_page' => ['required', 'boolean'],

            'chatbotSettings.*.allowed_origins' => ['nullable', 'string'],
            'chatbotSettings.*.rate_limit_per_minute' => ['required', 'integer', 'min:1', 'max:1000'],
            'chatbotSettings.*.session_rate_limit_per_minute' => ['required', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function mount(ProjectSettingsService $service): void
    {
        $this->project = app('ragbot.project');
        $projectSettings = $service->getForProject($this->project);
        $this->settings = $projectSettings->toArray();
        $this->isVectorStoreLocked = $projectSettings->isVectorStoreLocked();

        $this->projectName = $this->project->name;
        $this->currentLogo = $this->project->logo;

        // Initialize chatbot settings
        $this->loadChatbotSettings();
    }

    public function saveProjectSettings(ProjectRepositoryInterface $projectRepository): void
    {
        $this->validate([
            'projectName' => 'required|string|max:255',
            'projectLogo' => 'nullable|image|max:1024',
        ]);

        $data = [
            'name' => $this->projectName,
        ];

        if ($this->projectLogo) {
            $path = $this->projectLogo->store('logos', 'public');
            $data['logo'] = $path;
            $this->currentLogo = $path;
        }

        $projectRepository->update($this->project->id, $data);

        session()->flash('success', 'Project settings updated successfully.');
    }

    protected function loadChatbotSettings(): void
    {
        foreach ($this->chatbots as $chatbot) {
            $this->chatbotSettings[$chatbot->id] = [
                'allowed_origins' => implode("\n", $chatbot->allowed_origins ?? []),
                'rate_limit_per_minute' => $chatbot->rate_limit_per_minute ?? 60,
                'session_rate_limit_per_minute' => $chatbot->session_rate_limit_per_minute ?? 10,
            ];
        }
    }

    #[Computed]
    public function chatbots()
    {
        return app(ChatbotRepositoryInterface::class)->getForProject($this->project->id);
    }

    public function saveChatbotSettings(string $chatbotId, ChatbotRepositoryInterface $chatbotRepository): void
    {
        $this->validate([
            "chatbotSettings.{$chatbotId}.rate_limit_per_minute" => 'required|integer|min:1|max:1000',
            "chatbotSettings.{$chatbotId}.session_rate_limit_per_minute" => 'required|integer|min:1|max:100',
        ]);

        $chatbot = $chatbotRepository->findById($chatbotId);
        $settings = $this->chatbotSettings[$chatbotId];

        $origins = array_filter(array_map('trim', explode("\n", $settings['allowed_origins'])));

        $chatbotRepository->update($chatbot->id, [
            'allowed_origins' => $origins,
            'rate_limit_per_minute' => $settings['rate_limit_per_minute'],
            'session_rate_limit_per_minute' => $settings['session_rate_limit_per_minute'],
        ]);

        session()->flash('success', "Settings for {$chatbot->name} updated successfully.");
    }

    /**
     * Validate the LLM settings and ask for confirmation while the vector store is still unlocked.
     */
    public function saveLlmSettings(ProjectSettingsService $service): void
    {
        $this->validate();

        if ($this->isVectorStoreLocked) {
            $this->save($service);

            return;
        }

        $this->showVectorStoreConfirmation = true;
    }

    /**
     * Save the LLM settings. The first save also locks the chosen vector store.
     */
    public function save(ProjectSettingsService $service): void
    {
        $this->validate();

        $this->showVectorStoreConfirmation = false;

        $projectSettings = $this->persistSettings($service, $this->settings);

        if ($projectSettings) {
            $this->isVectorStoreLocked = $projectSettings->isVectorStoreLocked();
        }
    }

    /**
     * Save the widget settings without touching the vector store, so it stays unlocked.
     */
    public function saveWidgetSettings(ProjectSettingsService $service): void
    {
        $this->validate();

        $data = $this->settings;
        unset($data['vector_store'], $data['vector_store_custom_name']);

        $this->persistSettings($service, $data);
    }

    /**
     * Persist the given settings inside a transaction and flash the result.
     *
     * @param  array<string, mixed>  $data
     */
    protected function persistSettings(ProjectSettingsService $service, array $data): ?ProjectSetting
    {
        DB::beginTransaction();

        try {
            $projectSettings = $service->update($this->project, $data);

            DB::commit();
            session()->flash('success', 'Settings updated successfully.');

            return $projectSettings;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to update settings: '.$e->getMessage());
            session()->flash('error', 'Failed to update settings.');

            return null;
        }
    }

    /**
     * LLM providers that are shown but cannot be selected yet.
     *
     * Anthropic is disabled because there is no Anthropic embedding driver, and embeddings
     * would need a separate OpenAI key. See docs/project-catch.md.
     *
     * @return array<int, LlmProvider>
     */
    public static function unavailableLlmProviders(): array
    {
        return [LlmProvider::Anthropic];
    }

    /**
     * Vector stores that are shown but cannot be selected yet.
     *
     * MySQL is disabled because it scores every embedding in PHP with no index, which does not scale.
     *
     * @return array<int, VectorStore>
     */
    public static function unavailableVectorStores(): array
    {
        return [VectorStore::MySql];
    }

    public function render(): View
    {
        $provider = LlmProvider::tryFrom($this->settings['llm_provider']) ?? LlmProvider::OpenAI;

        $llmProviders = array_filter(
            LlmProvider::cases(),
            fn (LlmProvider $llmProvider): bool => $llmProvider !== LlmProvider::Stub || app()->environment('local', 'testing')
        );

        return view('ragbot::livewire.tenant.settings-manager', [
            'llmProviders' => $llmProviders,
            'unavailableLlmProviders' => self::unavailableLlmProviders(),
            'vectorStores' => VectorStore::cases(),
            'unavailableVectorStores' => self::unavailableVectorStores(),
            'availableModels' => $provider->models(),
            'availableEmbeddingModels' => $provider->embeddingModels(),
        ])->layout('ragbot::layouts.dashboard');
    }
}
