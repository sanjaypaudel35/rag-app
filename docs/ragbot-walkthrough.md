# Ragbot: A Guided Tour

Welcome! This guide walks you through **Ragbot** from start to finish: what it does, how to set it up, and how to use every part of the dashboard. Follow the steps in order and you'll have a working chatbot answering questions about your own documents in about 15 minutes.

---

## What is Ragbot, in one paragraph?

Ragbot lets a business upload its documents (PDFs, Word files, text) and get a **chatbot that answers questions using only those documents**. The bot can be tested inside the dashboard, called from any website through an API, or dropped onto a website as a ready-made chat widget.

Behind the scenes this is called **RAG** (Retrieval-Augmented Generation): when someone asks a question, Ragbot first *finds* the most relevant parts of your documents, then asks the AI to *answer* using those parts.

---

## Key ideas before you start

| Term | What it means here |
|---|---|
| **Project** | A **tenant**, meaning one customer or business. Each project has its own documents, chatbots, users, settings and billing. Stored in the `rag_projects` table. |
| **Member** | A person who logs in to a project. A project can have many members. |
| **Document** | A file or pasted text you upload so the chatbot can learn from it. |
| **Chunk** | A small piece of a document. Documents are cut into chunks so the bot can find the exact part it needs. |
| **Embedding** | A list of numbers that captures the *meaning* of a chunk. It lets Ragbot find chunks by meaning, not just matching words. |
| **Vector store** | The database where embeddings are kept and searched. |
| **Chatbot** | A bot you create inside a project and connect to some of your documents. |

---

## How things work today (and what doesn't exist yet)

- **A test project is ready for you.** Running the seeder creates a project called **Test Project** with the slug `test-project`.
- **You join it as a member.** You register yourself on that project's sign-up page. Every member belongs to exactly one project.
- **There's no sign-up for new businesses yet.** A new tenant (project) can't sign itself up. Projects are only created by the seeder for now. A proper onboarding flow is planned.
- **There's no platform admin (super admin) portal yet.** There's no single dashboard to see and manage all tenants. Each project is managed only from inside itself.

---

## Step 0: Run the app locally

You only need to do this once.

```bash
composer install
npm install
cp .env.example .env          # then set your database details (PostgreSQL + pgvector recommended)
php artisan key:generate
php artisan migrate --seed    # creates the tables and the Test Project
composer run dev              # starts the web server, queue worker, logs and Vite together
```

> **Important:** `composer run dev` also starts the **queue worker**. Documents are processed in the background by that worker. If it isn't running, uploads will sit at "Pending" forever.

The app runs at **http://localhost:8000**.

Emails (verification, password reset) are not actually sent locally. They're written to `storage/logs/laravel.log` (`MAIL_MAILER=log`), so look there for any links.

---

## Step 1: Register and log in

1. Open **http://localhost:8000/ragbot/tenant/test-project/register**
2. Fill in your first name, last name, email and password.
3. Log in at **http://localhost:8000/ragbot/tenant/test-project/login**

You'll land on the project **Dashboard**.

> Every project page lives under `/ragbot/tenant/{project-slug}/...`. The slug in the URL is how Ragbot knows which tenant you're in.

### The sidebar at a glance

| Menu | What you do there |
|---|---|
| **Dashboard** | Overview: your chatbots and total cost |
| **Documents** | Upload and manage documents |
| **Processing Queue** | Watch documents being processed, and retry failures |
| **Settings** | AI keys and models, vector store, chatbot limits, widget look |
| **Team** | Add other members to this project |
| **Chatbots** | Create chatbots, test them, get API keys |
| **Billing** | Token usage and cost, per chatbot and per model |
| **Activity Logs** | *Coming soon* (disabled) |
| **Integration Guide** | API docs and the widget embed code |
| **Developer Extension** | How developers can plug in their own embedding or vector store code |

---

## Step 2: Add your AI key first (do this before anything else!)

Nothing works without a valid AI key: no document processing, no chat.

Go to **Settings → LLM Setting** and fill in:

| Field | What to put | Notes |
|---|---|---|
| **LLM Provider** | **OpenAI** | The only option for now. Anthropic is shown as "coming soon" (see below). |
| **LLM API Key** | Your OpenAI key (`sk-...`) | Stored encrypted. The seeded test project has a **fake** key, so replace it. |
| **LLM Model** | e.g. `gpt-4o-mini` | The model that writes the answers. `gpt-4o-mini` is cheap and good for testing. |
| **Embedding Model** | e.g. `text-embedding-3-small` | The model that turns chunks into embeddings. |
| **Vector Store** | **pgvector** (recommended) or **Custom** | Where embeddings are stored. **This can only be chosen once.** |

When you click **Save LLM Settings** for the first time, a popup warns you that the vector store **can't be changed later**. Every document's embeddings live in that store, so switching would make the chatbot "forget" all your documents until everything was re-processed. Confirm, and the field locks.

**Why is Anthropic (Claude) disabled?** Every project needs an embedding model, and Anthropic doesn't provide one. All embedding models offered today are OpenAI's, which would mean entering two separate keys (Anthropic for chat, OpenAI for embeddings). Until that's built properly, the dashboard is OpenAI-only.

**Why is MySQL disabled as a vector store?** It searches embeddings in a slow way that doesn't scale beyond small test projects.

**What is "Custom"?** It's for developers who want their own vector database (e.g. Pinecone). You enter either a registered driver name or a full PHP class path. The **Developer Extension** page explains how.

---

## Step 3: Upload a document

Go to **Documents** and either:

- **Upload a file:** PDF, DOC, DOCX or TXT, up to **10 MB**, or
- **Paste text:** give it a title and paste the content.

You can search, filter, preview and delete documents on this page.

### What happens after you upload

Each document goes through a pipeline in the background:

```
 Upload ──► Extract text ──► Split into chunks ──► Create embeddings ──► Store in vector store ──► Completed
```

1. **Extract text** from the file.
2. **Chunk:** the text is cut into pieces of **500 characters**, each overlapping the previous piece by **50 characters**. The overlap keeps sentences from being cut in half and losing their meaning. Both numbers are set in `packages/sanjay/ragbot/config/ragbot.php` under `chunking`.
3. **Embed:** every chunk is sent to the embedding model. This runs as a **batch of parallel jobs**, one job per chunk, so large documents are processed quickly.
4. **Store:** each embedding is saved in the vector store you chose in Settings.

A document's status moves through **Pending → Processing → Completed** (or **Failed**).

---

## Step 4: Watch it in the Processing Queue

Open **Processing Queue** to see every document's progress.

- **Completed:** ready to be used by a chatbot.
- **Failed:** open it to see the error and which jobs failed. The most common cause is a missing or wrong API key (go back to Step 2). Fix the cause, then click the **Retry Processing** button (the circular-arrow icon) on that row.

If a document stays on **Pending**, the queue worker isn't running. Start it with `composer run dev`.

---

## Step 5: Create a chatbot

Go to **Chatbots → Create Chatbot**:

1. Give it a **name** (e.g. "Support Bot").
2. **Select the documents** it is allowed to use. Pick at least one. The bot will **only** answer from these documents, so you can have a "HR Bot" and a "Sales Bot" in the same project using different documents.
3. Click **Create**.

You'll be shown the chatbot's **API key** (it starts with `rb_c_`).

> **Copy the API key now.** It's shown only once. Ragbot stores only a scrambled (hashed) copy, so it can't show it again. If you lose it, click **Regenerate** next to the chatbot. The old key stops working immediately.

From the chatbot list you can also pause or resume a bot (the pause/play button), regenerate its key, or delete it.

The same page also has a **Project Master Key**. It works for the whole project rather than one bot. Keep it for server-side or admin use, and give websites the chatbot's own key instead.

---

## Step 6: Test chat in the dashboard

On the **Chatbots** page, click **Test Chat** on a chatbot. A chat window opens right in the dashboard.

Ask a question that your document answers. Behind the scenes Ragbot:

1. Turns your question into an embedding.
2. Searches the chatbot's documents in two ways at once: **by meaning** (vector search) and **by keywords** (full-text search).
3. Combines both result lists and keeps the **top 5** most relevant chunks.
4. Sends those chunks, plus the recent conversation, to the AI model.
5. Shows you the answer, and records the tokens used for billing.

Try asking something your documents *don't* cover. The bot is told to reply that the answer isn't in its knowledge base, rather than invent one.

---

## Step 7: Put the chatbot on a real website

You have two choices. Both are explained on the **Integration Guide** page.

### Option A: Ready-made chat widget (no coding)

Copy the script tag from **Integration Guide** and paste it just before `</body>` on your website:

```html
<script
    src="http://localhost:8000/ragbot/api/widget.js?api_key=YOUR_API_KEY"
    data-api-key="YOUR_API_KEY"
    data-base-url="http://localhost:8000"
></script>
```

A chat bubble appears on the page.

**Change how the widget looks** in **Settings → Widget Setting**:

| Option | What it does |
|---|---|
| Chat Widget Enabled | Turns the widget on or off for the whole project |
| Widget Title | Text in the chat window header |
| Brand Color | Color of the button, header and the user's messages |
| Widget Position | Bottom **left** or bottom **right** of the screen |
| Full Page Mode | Makes the chat window larger |

There's a live preview next to the settings.

### Option B: Build your own chat UI with the API

Send a request from your own app:

```bash
curl -X POST http://localhost:8000/ragbot/api/v1/chat \
     -H "X-Api-Key: rb_c_your_chatbot_key" \
     -H "Content-Type: application/json" \
     -d '{"message": "What is your refund policy?"}'
```

- The response looks like this:

  ```json
  {
      "message": "Refunds are available within 30 days of purchase...",
      "session_id": "9b2c...",
      "conversation_id": "01a2...",
      "timestamp": "2026-12-02T10:15:00.000Z"
  }
  ```

- `message` is the bot's answer. Send the same **`session_id`** with the user's next messages, so the bot remembers the conversation.
- `GET /ragbot/api/v1/ping` (with the key) checks that your key works.

---

## Step 7½: Lock down each chatbot (Chatbot Setting)

Go to **Settings → Chatbot Setting** and click a chatbot to open its settings. There are three settings, and each one protects you from a different problem.

| Setting | Default | Allowed values | Protects you from |
|---|---|---|---|
| **Allowed Origin URLs** | Empty (no restriction) | One URL per line, `*`, or `*.domain.com` | Other websites using your bot |
| **Global Rate Limit** | 60 requests / minute | 1 to 1,000 | A huge AI bill |
| **Session Rate Limit** | 10 requests / minute | 1 to 100 | One visitor hogging the bot |

Click **Save** for that chatbot after changing anything. Every request to `/ragbot/api/v1/chat` and `/ragbot/api/v1/ping` is checked against these settings.

### Allowed Origin URLs: who may use this bot

**What it is.** A list of websites allowed to talk to this chatbot. An "origin" is the start of a web address: the scheme, the domain and the port, for example `https://mycompany.com` or `http://localhost:3000`.

**Why it matters.** The widget's API key is written into your web page, so **anyone can see it** by viewing the page source. Without an origin list, someone could copy your key, paste the widget onto *their* site, and every question their visitors ask would be answered with **your documents** and billed to **your AI account**. The origin list makes the chatbot refuse requests that come from a website you haven't listed.

**How to fill it in:**

```
https://mycompany.com
https://www.mycompany.com
*.mycompany.com
http://localhost:8000
```

- **One origin per line.**
- **Match the address exactly:** `https://mycompany.com` and `http://mycompany.com` are different, and so are `mycompany.com` and `www.mycompany.com`. Leave off any trailing slash or path (`https://mycompany.com/`, `https://mycompany.com/help` won't match).
- **`*.mycompany.com`** allows every subdomain (`https://shop.mycompany.com`, `https://help.mycompany.com`), but **not** `https://mycompany.com` itself, so add that on its own line too.
- **`*`** allows every website. Fine for local testing, not for production.
- **Leaving it empty** also allows every website. Ragbot only restricts once you add at least one entry.

**What a blocked request sees:** a `403` error saying *Unauthorized Origin*, with a hint naming the origin to add.

Things to know:

- **Add your test addresses too.** If you test the widget from `http://localhost:8000` or a staging site, list those as well, or the widget will stop working there.
- **Server-to-server calls (curl, your backend) send no origin.** Once the list has entries (other than `*`), these calls are blocked with `403`. If you call the API from your own server, either keep that on a separate chatbot without an origin list, or use `*`.
- **It stops browsers, not determined attackers.** A browser always sends the real website address and can't fake it, so this blocks someone reusing your widget on their site. A script outside a browser *can* fake the origin, though, which is why the rate limits below matter as well.

### Global Rate Limit: total requests per minute for the whole bot

**What it is.** The maximum number of requests this chatbot will accept **per minute, from everyone combined**. Default: **60**. Allowed range: **1 to 1,000**.

**Why it matters most.** Every chat message costs real money: Ragbot sends the question, the matching document chunks and the recent conversation to the AI, and you pay for those tokens. If the key leaks or a script attacks the bot, nothing else stops it from sending thousands of messages an hour. The global limit is your **ceiling on spend**. At 60 per minute, the worst case is 3,600 answers an hour, and you can work out exactly what that costs using the Billing prices in Step 8.

**How to pick a value.** Estimate your busiest minute: *how many people chat at the same time × how many messages each sends per minute*, then add some headroom.

| Situation | Suggested value |
|---|---|
| Testing, or a small internal bot | 20–60 (the default is fine) |
| Small business website | 60–120 |
| Busy public website | 200+, and watch **Billing** closely |

Set it too **low** and real visitors are turned away at busy times: once the limit is hit, **every** visitor gets a `429 Too many requests for this chatbot` error until the minute resets. Set it too **high** and a leaked key can run up a large bill quickly.

### Session Rate Limit: requests per minute for one visitor

**What it is.** The maximum number of requests **one conversation** can make per minute. Default: **10**. Allowed range: **1 to 100**.

Ragbot tells conversations apart by the `session_id` sent with each message (the widget does this for you). If a request has no `session_id`, the visitor's **IP address** is used instead.

**Why it matters.** Without it, one person or one script could use up the whole global limit by themselves and lock out every other visitor. The session limit makes sure **one visitor can't crowd out everyone else**. A real person typing reads each answer before asking again, so they rarely send more than a few messages a minute. Ten is generous for a human and slows a script down hard.

**How to pick a value.** Keep it well **below** the global limit; otherwise it does nothing useful. 5–15 suits most chat sites. Raise it only if your own app sends many requests per conversation on purpose.

When the limit is hit, that visitor gets `429 Too many requests for this session`. Other visitors are not affected.

### How the two limits work together

```
 Request ──► Global limit reached? ──yes──► 429 (everyone is blocked)
                    │ no
                    ▼
            Session limit reached? ──yes──► 429 (only this visitor is blocked)
                    │ no
                    ▼
               Answer the question (counts toward both limits)
```

- Both counters reset **one minute** after the first request in that minute.
- Requests that are blocked are **not** counted, so a blocked visitor isn't punished further.
- Each chatbot has its **own** limits. A busy "Sales Bot" won't use up the "HR Bot"'s allowance.

**A sensible production setup:** list only your real domains in **Allowed Origin URLs**, keep **Session Rate Limit** around 10, and set **Global Rate Limit** to your expected peak plus about 50%. Then check **Billing** after the first week and adjust.

---

## Step 8: Check usage and cost in Billing

Open **Billing** and choose a date range (**From** / **To**).

You'll see:

- **Input Tokens:** tokens sent *to* the AI (your question, the document chunks found, and the chat history).
- **Output Tokens:** tokens the AI *wrote back* in its answers.
- **Estimated Cost:** in US dollars.
- **Chatbot Performance Breakdown:** usage and cost for **each chatbot**, broken down by **each AI model** it used.

### How the cost is calculated

Each answer records its input and output tokens. The cost is:

```
cost = (input tokens ÷ 1,000,000 × input price) + (output tokens ÷ 1,000,000 × output price)
```

The prices used (US dollars per 1 million tokens):

| Model | Input | Output |
|---|---|---|
| gpt-4o | $5.00 | $15.00 |
| gpt-4o-mini | $0.15 | $0.60 |
| claude-3-5-sonnet | $3.00 | $15.00 |
| claude-3-haiku | $0.25 | $1.25 |

Example: a gpt-4o-mini answer using 2,000 input tokens and 300 output tokens costs (2,000 ÷ 1M × 0.15) + (300 ÷ 1M × 0.60) = **$0.00048**.

Good to know:

- These are **estimates** based on a hard-coded price list in `CostCalculator`. The provider's real bill may differ a little.
- **Embedding costs are not counted yet**, only chat answers. Embedding is very cheap, but it's a gap.
- An unknown model is charged at gpt-4o-mini prices.

---

## Step 9: Invite your team

Go to **Team**. In the **Invite Team Member** form, enter their first name, last name, email and a starting password, then click **Invite Member**.

- They become a member of **this project only**.
- A verification email is sent (locally, look in `storage/logs/laravel.log`).
- They log in at `/ragbot/tenant/test-project/login` with the password you set.
- All members currently have the **same access**. There are no roles (admin, viewer, etc.) yet.

Each member can update their own name, photo and password under **Profile**.

---

## Quick test checklist

Use this to check that everything works end to end:

- [ ] `composer run dev` is running (server **and** queue).
- [ ] Registered and logged in to `test-project`.
- [ ] Real OpenAI key saved in **Settings → LLM Setting**, vector store confirmed.
- [ ] Uploaded a small TXT or PDF in **Documents**.
- [ ] **Processing Queue** shows it as **Completed**.
- [ ] Created a chatbot with that document and copied its API key.
- [ ] Asked a question in the test chat and got an answer from the document.
- [ ] Called `/ragbot/api/v1/chat` with `curl` and got an answer.
- [ ] Pasted the widget script into a test HTML page and chatted through the bubble.
- [ ] Changed the widget color in **Settings → Widget Setting** and saw it update.
- [ ] Added your site to **Allowed Origin URLs** and confirmed an unlisted site gets a `403`.
- [ ] Set **Session Rate Limit** to 2, sent 3 quick messages, got a `429`, then set it back.
- [ ] Saw the tokens and cost in **Billing**.
- [ ] Invited a teammate in **Team** and logged in as them.

---

## Troubleshooting

| Problem | Likely cause and fix |
|---|---|
| Document stuck on **Pending** | The queue worker isn't running. Start `composer run dev`. |
| Document **Failed** | Usually a missing or invalid OpenAI key. Fix it in Settings, then **Retry** from the Processing Queue. |
| Chat says something went wrong | Check the API key and model in Settings. Look at the logs panel from `composer run dev`. |
| Widget doesn't appear | Widget is disabled in Settings, the API key is wrong, or the site isn't in **Allowed Origin URLs**. |
| API returns 403 *Unauthorized Origin* | The website isn't in **Allowed Origin URLs**, or the address doesn't match exactly (`http` vs `https`, `www`, port). For `curl` or server calls, see the note in Step 7½. |
| API returns 429 | You hit a rate limit. The error says whether it's the chatbot (global) or the session limit. Wait a minute or raise it in **Settings → Chatbot Setting**. |
| Can't find the API key | It's only shown once. Use **Regenerate key** on the Chatbots page. |
| Page changes don't show | Restart `npm run dev`, or run `npm run build`. |

---

## Work remaining to make this a full SaaS

Ragbot works well inside a single project today. These are the main pieces still needed to sell it as a product to many businesses:

### 1. Tenant self sign-up and onboarding
Let a new business create its own project: sign up → name the business → set up the first chatbot. A guided first-run wizard should replace the manual seeder.

### 2. Super admin (platform) dashboard
One place for the platform team to see and manage **all tenants**: activate or suspend projects, see usage and cost per tenant, view failed jobs per tenant, and help with support.

### 3. Payments and subscriptions
Connect a payment provider (e.g. Stripe through Laravel Cashier) for plans, trials, invoices and automatic renewal. Enforce plan limits (number of documents, chatbots, messages per month).

### 4. Research: how to charge tenants
Decide the pricing model. Options to compare:
- **Flat monthly plans** (e.g. Starter / Pro / Business) with usage limits.
- **Pay per message** or per 1,000 tokens, with a margin over the AI provider's cost.
- **Hybrid:** a base plan plus extra charges for heavy usage.
- **Bring your own key** vs. **we provide the AI key** (simpler for the customer, but we pay the AI bill and must price for it).

Embedding costs also need to be tracked before usage-based pricing is fair.

### 5. Research: how to market to tenants
Who is the ideal customer (e.g. small businesses, clinics, e-commerce, schools)? How do we reach them: landing page, free trial, demo videos, content and SEO, partnerships, marketplace listings?

### 6. Redesign the dashboard for non-technical users
Business owners don't care about "LLM provider", "embedding model" or "vector store". They care that **their customers get good automatic replies**. The dashboard should:
- Hide technical settings behind sensible defaults, or move them to an "Advanced" section.
- Use plain words: "Your knowledge base" instead of "documents and embeddings", "Assistant" instead of "chatbot", "Plan and usage" instead of "tokens".
- Guide the user: *Add your info → Customize your assistant → Put it on your website*.
- Let the platform provide the AI key, so customers never need one.

### 7. WhatsApp and Messenger integration
Let tenants connect their bot to **WhatsApp Business**, **Facebook Messenger** (and later Instagram, Telegram), so customers can get answers where they already chat, not only on the website.

### 8. Other smaller items
- **Team roles:** owner, admin, member, viewer.
- **Activity logs:** the menu item is already there, marked "Soon".
- **Anthropic (Claude) support:** needs either a separate embedding key or a Claude-compatible embedding provider (e.g. Voyage AI).
- **Streaming answers:** show the reply word by word as it's written.
- **Document sync:** auto-import from Google Drive, Notion or a website.
- **Production queue setup:** Redis plus Horizon, with separate queues for chat and embedding.

---

*Questions? Ask the Ragbot team. For a technical deep dive, see `docs/project-catch.md`.*
