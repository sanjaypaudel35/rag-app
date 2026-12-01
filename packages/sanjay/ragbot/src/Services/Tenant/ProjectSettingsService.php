<?php

namespace Sanjay\Ragbot\Services\Tenant;

use Sanjay\Ragbot\Contracts\Repositories\ProjectSettingRepositoryInterface;
use Sanjay\Ragbot\Models\Project;
use Sanjay\Ragbot\Models\ProjectSetting;

/**
 * Manages per-tenant AI and integration configuration.
 */
class ProjectSettingsService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected ProjectSettingRepositoryInterface $repository
    ) {}

    /**
     * Updates project settings.
     *
     * The vector store can be chosen once. The first update that includes `vector_store`
     * saves it and locks it, and later updates ignore any vector store change.
     */
    public function update(Project $project, array $data): ProjectSetting
    {
        /** @var ProjectSetting|null $existing */
        $existing = $this->repository->findOneBy(['project_id' => $project->id]);

        unset($data['vector_store_locked_at']);

        if ($existing?->isVectorStoreLocked()) {
            unset($data['vector_store'], $data['vector_store_custom_name']);
        } elseif (array_key_exists('vector_store', $data)) {
            $data['vector_store_locked_at'] = now();
        }

        /** @var ProjectSetting $settings */
        $settings = $this->repository->updateOrCreate(
            ['project_id' => $project->id],
            $data
        );

        return $settings;
    }

    /**
     * Get settings for a project.
     */
    public function getForProject(Project $project): ProjectSetting
    {
        /** @var ProjectSetting|null $settings */
        $settings = $this->repository->findOneBy(['project_id' => $project->id]);

        if (! $settings) {
            $settings = $this->repository->create([
                'project_id' => $project->id,
                'llm_provider' => config('ragbot.llm.default'),
                'llm_model' => config('ragbot.llm.providers.'.config('ragbot.llm.default').'.model'),
                'llm_model_for_embedding' => config('ragbot.embedding.providers.'.config('ragbot.embedding.default').'.model'),
                'llm_api_endpoint' => config('ragbot.llm.providers.'.config('ragbot.llm.default').'.base_url'),
                'embedding_api_endpoint' => config('ragbot.embedding.providers.'.config('ragbot.embedding.default').'.base_url'),
                'embedding_provider' => config('ragbot.embedding.default'),
                'embedding_provider_custom_name' => null,
                'vector_store' => config('ragbot.vector_store.default'),
                'vector_store_custom_name' => null,
                'widget_enabled' => config('ragbot.widget.enabled'),
            ]);
        }

        return $settings;
    }
}
