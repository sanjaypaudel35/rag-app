# Project Catch-Up — RAG App (`sanjay/ragbot`)

A quick guide to where the project stands. It is based on the code as of 2026-12-02. Older notes in `project-context.md` are partly out of date, and where they disagree with this doc, the code wins.

---

## 1. What it is

A Laravel 13 app that hosts a **multi-tenant RAG chatbot platform**. Nearly all the logic is in a local package:

```
packages/sanjay/ragbot/        ← namespace Sanjay\Ragbot
  src/ Models, Repositories, Services/Tenant, Jobs, Livewire, Http
  database/migrations          ← core tables
database/migrations/           ← later rag_* changes live here (see §6)
```

**Stack:** PHP 8.3 · Laravel 13 · Livewire 4 + Flux UI · Tailwind 4 · PostgreSQL + pgvector (MySQL fallback) · Fortify auth · database queue.

**Core flow**

```
Upload doc → extract text → chunk → embed (batched jobs) → store vectors
User query → embed → hybrid search (vector + keyword, RRF) → prompt + history → LLM → answer + token/cost tracking
```

---

## 2. Is it multi-tenant? **Yes.**

| Question | Answer |
|---|---|
| What is a tenant? | A **Project** (`rag_projects` table). |
| Isolation model | **One shared database with row-level isolation.** Every tenant table has a `project_id` column that is a foreign key to `rag_projects` with cascade delete. |
| How is the tenant resolved? | **Web:** the URL `/tenant/{project_slug}/...` → `ResolveProjectFromSlug`. **API:** the `X-Api-Key` header → `ResolveProjectFromApiKey`. A chatbot key (`rb_c_…`) is tried first, then the project master key. |
| Where is it stored? | In the service container, as `app('ragbot.project')` (and `app('ragbot.chatbot')` when a chatbot key was used). |
| How are queries scoped? | The `BelongsToProject` trait adds a global scope (`where project_id = current`) and fills in `project_id` automatically when a row is created. Repositories also filter by `project_id` explicitly. |
| Files | Stored under `storage/.../ragbot/{project_id}/documents/` |
| Users | `ragbot_users` belong to **exactly one project**, and an email is unique *within* a project. Logins go through a separate `ragbot` guard. |

### Weak spots to know about

- **The global scope only applies while a project is bound.** Queue jobs, artisan commands and tinker start with no project bound, so their queries are **not** scoped automatically. `EmbedChunkJob` binds the project itself; the other jobs rely on explicit IDs.
- **`Chatbot` does not use `BelongsToProject`.** It is scoped by hand in `ChatbotRepository`.
- **`rag_chatbot_documents` has no `project_id` column.** It is only scoped indirectly, through the chatbot and document it links.
- **`rag_chatbot_model_usage.project_id` is nullable.**
- **`rag_projects.is_active` is only checked for API-key lookups.** A slug lookup (the web dashboard) ignores it.
- **There is no way to create a project in the app.** Projects only come from the seeder or factories. Tenant registration needs an existing slug.
- **The platform `users` table is not linked to projects at all.** Platform auth sits behind the `ragbot.features.platform_auth` flag.

---

## 3. Tables (what holds what)

All primary keys are UUIDs. All tables have timestamps.

```
rag_projects ─┬─ rag_project_settings (1:1)
              ├─ ragbot_users
              ├─ rag_documents ── rag_document_chunks ── rag_embeddings
              ├─ rag_chatbots ─┬─ rag_chatbot_documents ── rag_documents
              │                └─ rag_chatbot_model_usage
              └─ rag_conversations (chatbot_id nullable) ── rag_messages
```

| Table | Holds | Key columns |
|---|---|---|
| `rag_projects` | **The tenant** | name, slug (unique), logo, api_key (**stored as a sha256 hash**), is_active, settings (json) |
| `rag_project_settings` | One row per project: config plus usage totals | llm_provider, llm_api_key (encrypted), llm_model, llm_model_for_embedding, llm_api_endpoint, embedding_api_endpoint, vector_store, vector_store_custom_name, vector_store_locked_at, widget_* (enabled, color, title, logo, position, full_page), total_tokens_used / input / output, total_cost, total_conversations |
| `ragbot_users` | Users who log in to a tenant | project_id, firstname, lastname, name, email (unique per project), email_verified_at, profile_photo_path, password |
| `rag_documents` | Uploaded or pasted documents | name, file_path, mime_type, status (pending / processing / completed / failed), processing_batch_id, error_message |
| `rag_document_chunks` | Text chunks of a document | document_id, content (full-text indexed), chunk_index, token_count |
| `rag_embeddings` | One vector per chunk | chunk_id, vector (pgvector 1536, or json on MySQL) |
| `rag_chatbots` | Embeddable bots inside a project | name, api_key (`rb_c_…`), is_active, allowed_origins (json), rate_limit_per_minute (60), session_rate_limit_per_minute (10), token/cost totals, total_conversations, soft deletes |
| `rag_chatbot_documents` | Pivot: which documents a bot may search | chatbot_id, document_id |
| `rag_chatbot_model_usage` | Usage per bot per model | chatbot_id + model (unique together), input/output tokens, cost, project_id |
| `rag_conversations` | A chat session | chatbot_id (nullable), session_id, metadata |
| `rag_messages` | Chat messages | conversation_id, role (user / assistant), content, model, input_tokens, output_tokens |
| `users` | Platform (non-tenant) users, from the Laravel default | — |
| `jobs`, `job_batches`, `failed_jobs`, `cache` | Laravel infrastructure | — |

---

## 4. Features

**Tenant dashboard** (`/tenant/{slug}/…`, Livewire)

| Page | What it does |
|---|---|
| Auth | Register (then log in manually), login, logout, email verification, forgot/reset password, all scoped to the project |
| Dashboard | Chatbot list and total cost |
| Documents | Upload PDF/DOCX/TXT (max 10 MB) or paste text; search, filter, preview, delete |
| Processing Queue | Pipeline status per document, view failed jobs, retry |
| Chatbots | Create bots, assign documents, test-chat in the browser, regenerate the project key |
| Settings | LLM provider, model, key and endpoint; embedding model; vector store (chosen once, then locked); widget look; per-bot settings. See §7 for what is disabled for now. |
| Team | List and add users (**no roles or permissions**) |
| Billing | Token and cost charts and totals per model |
| Profile | Update name, photo and password |
| Integration Guide | Embed snippet for the widget |

**Public API** (`/{prefix}/api/v1`, default prefix `ragbot`)
- `POST /chat` takes `X-Api-Key` plus `{message, session_id}` and returns the answer. Middleware runs in this order: resolve tenant → auth → per-bot CORS (`allowed_origins`) → rate limits (per bot and per session).
- `GET /ping` is a health check that needs a key.
- `GET /widget.js?api_key=` serves an embeddable vanilla-JS chat widget. It returns empty JS when the widget is disabled or the key is invalid.

**RAG engine**
- **Document pipeline:** `ProcessDocumentJob` → `ChunkDocumentJob` (500-character chunks with 50 characters of overlap) → `EmbedChunksJob` (a `Bus::batch` of `EmbedChunkJob`s) → `MarkDocumentAsCompletedJob`. If any chunk fails, the document is marked `failed` with an error message.
- **Hybrid retrieval:** vector search (top 20) plus keyword/BM25 search (top 20), merged with Reciprocal Rank Fusion (k = 60) down to the top 5. When a chatbot key is used, the search is limited to that bot's documents.
- **Swappable drivers.** Each of these uses a Manager with `extend()`, so you can plug in your own driver:
  - LLM: OpenAI, Anthropic, Stub
  - Embeddings: OpenAI, Stub
  - Vector store: pgvector, MySQL, or custom
- **Usage tracking:** every reply records model and tokens. `CostCalculator` works out the cost, and totals roll up to the chatbot, the per-model usage table and the project settings.

**Main code locations:** services in `src/Services/Tenant/`, contracts in `src/Contracts/`, settings in `config/ragbot.php`.

---

## 5. Can it be extended to "real" SaaS multi-tenancy?

**Yes, without much trouble.** The hard part is already done: every tenant table has `project_id`, there is one place where the tenant is resolved (the container binding), there is a scoping trait, and repositories and services sit behind interfaces. What's missing is the **account layer above projects**:

| Gap | Suggested change |
|---|---|
| A user belongs to exactly one project | Add `organizations` (or `accounts`) and a `project_user` pivot with a `role` column. Make users global, or keep `ragbot_users` and add memberships. |
| No way to create projects | Add an onboarding flow: create org → create project → create settings row → generate key. |
| No roles | Use the pivot role (owner / admin / member) plus Laravel Policies. |
| Scoping can be skipped | Add `BelongsToProject` to `Chatbot`, add `project_id` to `rag_chatbot_documents`, make `rag_chatbot_model_usage.project_id` NOT NULL. Give queued jobs a `project_id` and bind the tenant in a job middleware. |
| `is_active` is ignored on web | Check it in `ResolveProjectFromSlug`. |
| Billing is only reporting | Add plans, quotas and enforcement (e.g. Cashier). The token and cost totals already exist. |
| Need stronger isolation later | Postgres row-level security, or a schema per tenant. The `ragbot.project` binding makes either one a small change. |

`project-context.md` already lists these as "future scope": a super admin, multi-project per account, team roles, billing, streaming and document sync.

---

## 6. Gotchas

- **Migrations are split between the package and the app.** Widget config, token usage, model usage, chatbot soft deletes and `is_active`, and `processing_batch_id` are all in the app's `database/migrations`. The package is **not self-contained** until these move into it.
- **The `LlmModel` enum is old.** It lists gpt-4o / gpt-4o-mini, claude-3-5-sonnet and claude-3-haiku.
- **Run the app with `composer run dev`.** It starts the server, queue worker, logs and Vite. Document processing **needs the queue worker running**.
- **Tests** are in `packages/sanjay/ragbot/tests` (PHPUnit). They cover repositories and their scoping, services, the API, auth and strategy resolution.
- **Code conventions** are in `GEMINI.md` (loaded through `CLAUDE.md`) and `project-context.md`: use double quotes, put logic in Controller → Service → Repository, and scope every repository query by `project_id`.

---

## 7. Settings that are disabled for now

These limits apply to the tenant **Settings → LLM Setting** tab.

### Anthropic is shown but can't be selected (marked "coming soon")

Only **OpenAI** can be chosen as the LLM provider. Anthropic still appears in the list but is disabled.

**Why:** there is no Anthropic embedding driver.

- Every project needs embeddings in two places: when its documents are processed (`EmbedChunkJob`) and when each chat question is embedded (`RetrievalService`). Both go through `EmbeddingManager`.
- `EmbeddingManager::resolve()` picks the embedding driver from the **LLM provider**. With `anthropic` it finds no driver and throws `Embedding driver [anthropic] not supported`. Document processing and chat would both fail.
- Anthropic does not offer an embeddings API, so there is no Anthropic embedding class to add. The embedding model list in Settings only offers OpenAI models (`text-embedding-3-*`, `ada-002`).
- Even if Anthropic projects were sent to OpenAI for embeddings, `OpenAIEmbeddingService` uses the project's single `llm_api_key`. That would be the Anthropic key, so OpenAI would reject it with a 401.

**Two ways to turn Anthropic back on:**

| Option | What it takes | Trade-off |
|---|---|---|
| **A. Two API keys** | Add `embedding_provider` and `embedding_api_key` settings. Resolve embeddings from `embedding_provider`, not `llm_provider`. The tenant enters an Anthropic key for chat and an OpenAI key for embeddings. | Small change. Tenants need two provider accounts. |
| **B. One key per provider** | Build an embedding class that pairs with Claude, for example `VoyageEmbeddingService` (Voyage AI is Anthropic's recommended embedding partner), so that one provider setup covers both chat and embeddings. | Better experience for tenants. Voyage vectors are 1024 or 2048 dimensions, not 1536, so the vector column needs to handle different sizes. |

Whichever option is chosen, changing the embedding model changes the vectors. A project that already has documents would need all of them re-embedded.

The disabled options are listed in `SettingsManager::unavailableLlmProviders()`. The Stub provider only appears in the `local` and `testing` environments.

### MySQL vector store is shown but can't be selected

The choices are **pgvector** (the default) or **Custom**. `MysqlVectorStoreService` loads every embedding in the project into PHP and scores each one there, with no index. That's acceptable for a demo but too slow and memory-hungry for real tenants. Projects already locked to MySQL keep working. The disabled list is in `SettingsManager::unavailableVectorStores()`.

### Custom vector store

When **Custom** is chosen, the tenant enters one of these:

1. **A driver name** registered with `VectorStoreManager::extend('pinecone', fn () => new PineconeStore)` in a service provider's `boot()` method, or
2. **A full class path** such as `App\Services\PineconeStore`, which must implement `Sanjay\Ragbot\Contracts\Services\VectorStoreInterface`.

The settings page links to the Developer Extension Guide (`/tenant/{slug}/developer-extension`, route `ragbot.developer-extension`).

### The vector store is locked after the first save

- The new `vector_store_locked_at` column records when the tenant confirmed their choice. `ProjectSetting::isVectorStoreLocked()` checks it.
- Before the first save of the LLM Setting tab, a confirmation popup explains that the choice is permanent. After that, the field is disabled and `ProjectSettingsService::update()` ignores any vector store change.
- Saving the **Widget** tab does not lock the vector store.
- **Why it's locked:** every chunk's embedding is stored in the chosen store. Switching stores would leave those embeddings behind, so search and chat would return nothing until every document was re-processed and re-embedded, which costs time and API usage.
- The migration locks existing projects that already have documents.
- Before this change, settings were created with `vector_store = pgvector` and every later change was blocked, so tenants could never choose Custom. The lock column fixes that.
