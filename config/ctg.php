<?php

/*
|--------------------------------------------------------------------------
| ctg_1 context graph settings
|--------------------------------------------------------------------------
|
| Policy values and model settings. See contextGraph.md §5 (policies) and
| §8 (embeddings). When a policy value changes, record it in §9 and bump
| prompt_version.
|
*/

return [

    'embedding' => [
        'provider' => env('EMBEDDING_PROVIDER', 'gemini'),
        'model' => env('EMBEDDING_MODEL') ?: null, // null = provider default (laravel/ai)
        'dimensions' => (int) env('EMBEDDING_DIMENSIONS', 1536),
    ],

    // D-0016: the app's text AI is Gemini (Claude is used only for development via Claude Code)
    'text_provider' => env('AI_TEXT_PROVIDER', 'gemini'),
    'summary_model' => env('AI_SUMMARY_MODEL', 'gemini-4-hydrogen'),
    'fast_model' => env('AI_FAST_MODEL', 'gemini-3.1-flash-lite'),
    'image_provider' => env('AI_IMAGE_PROVIDER', 'gemini'),
    'image_model' => env('AI_IMAGE_MODEL') ?: null,

    // P-002: similarity at or above this + "duplicate" verdict goes to review
    'dup_review_threshold' => 0.88,

    // P-004: supports / extends / prerequisite_of / example_of auto-apply threshold
    'auto_link_confidence' => 0.80,

    // §4.5 step 1: minimum cosine similarity for link candidates
    'candidate_min_similarity' => 0.75,

    // P-001: ASR fallback when no subtitle track exists
    'asr_fallback_enabled' => (bool) env('CTG_ASR_FALLBACK', false),

    // §4.4: transcripts above this estimate are not summarized (map-reduce is not implemented, D-0018).
    // Gemini models accept far more than the 120k assumed for Claude at design time.
    'max_transcript_tokens' => (int) env('CTG_MAX_TRANSCRIPT_TOKENS', 600000),

    // Timestamps are stored in UTC (config/app.php); screens show them in this zone.
    'display_timezone' => env('CTG_DISPLAY_TIMEZONE', 'Asia/Tokyo'),

    // P-007: max length of evidence quotes
    'quote_max_chars' => 100,

    // P-009 (D-0024): cost / risk / benefit estimates on the review screen.
    // Video evidence first; Gemini Google Search grounding fills gaps (labelled "web").
    'assessment' => [
        'web_search' => (bool) env('CTG_WEB_ASSESSMENT', true),
        'max_searches' => (int) env('CTG_WEB_ASSESSMENT_MAX_SEARCHES', 3),
    ],

    // P-011 (D-0037): LLM chats need a login or JavaScript, so they are never fetched; a human pastes the text.
    'chat_hosts' => [
        'chatgpt.com' => 'ChatGPT',
        'chat.openai.com' => 'ChatGPT',
        'claude.ai' => 'Claude',
        'gemini.google.com' => 'Gemini',
        'aistudio.google.com' => 'Google AI Studio',
        'g.co' => 'Gemini',
        'copilot.microsoft.com' => 'Copilot',
        'perplexity.ai' => 'Perplexity',
        'www.perplexity.ai' => 'Perplexity',
        'grok.com' => 'Grok',
        'chat.deepseek.com' => 'DeepSeek',
        'chat.mistral.ai' => 'Le Chat',
        'poe.com' => 'Poe',
    ],

    // D-0038: OKF (Open Knowledge Format v0.3) export settings (DB remains the single source of truth).
    'okf' => [
        'format_version' => '0.3',
        'export_path' => env('CTG_OKF_EXPORT_PATH', storage_path('app/private/okf')),
        'default_stale_days' => (int) env('CTG_OKF_STALE_DAYS', 180),
    ],

    // D-0040: Stage 3 quality & freshness management (sources / verified / stale_after).
    'quality' => [
        'expiring_soon_days' => (int) env('CTG_QUALITY_EXPIRING_DAYS', 30),
        'low_confidence_threshold' => 0.65,
        'category_stale_days' => [
            'AI活用' => 90,
            'ツール' => 90,
            'ビジネス' => 180,
            '運用' => 180,
            '学習法' => 365,
            '設計' => 365,
            // D-0049: MarketResearch Phase 1 categories
            '顧客ペイン' => 180,
            '競合・代替手段' => 60,
            '価格・支払意欲' => 60,
            '市場トレンド・規制' => 90,
            '獲得チャネル' => 120,
        ],
    ],

    // D-0041: Stage 4 decision learning (prediction vs execution outcome feedback loop).
    'learning' => [
        'inject_into_assessments' => (bool) env('CTG_LEARNING_INJECT_ASSESSMENTS', true),
        'max_lessons_per_prompt' => (int) env('CTG_LEARNING_MAX_LESSONS', 3),
    ],

    // Cloudflare Quick Tunnel management & URL email notification (ctg:send-tunnel-url, /maintenance?tab=settings)
    'tunnel' => [
        'notify_to' => env('CTG_TUNNEL_NOTIFY_TO', 'nisimo240@gmail.com'),
        'metrics_url' => env('CTG_TUNNEL_METRICS_URL') ?: null,
        'binary' => env('CTG_CLOUDFLARED_BINARY') ?: null,
        'target_url' => env('CTG_TUNNEL_TARGET_URL', env('LARAVEL_SAIL') ? 'http://127.0.0.1:80' : 'http://localhost:8081'),
        'metrics_address' => env('CTG_TUNNEL_METRICS_ADDRESS', '127.0.0.1:20241'),
    ],

    // LINE Messaging API push notification (scripts/tunnel.sh, /maintenance?tab=settings)
    'line' => [
        'channel_access_token' => env('LINE_CHANNEL_ACCESS_TOKEN') ?: null,
        'operator_user_id' => env('LINE_OPERATOR_USER_ID') ?: null,
    ],

    // Bump whenever prompts or policies change (contextGraph.md §5)
    // v2 (D-0020): the linker sees only relations valid between two know-hows
    // v3 (D-0023): the answerer reports coverage full / partial / none
    // v4 (D-0024): impact_assessor prompt (cost / risk / benefit with web search)
    // v5 (D-0024): the reviewer can add an instruction to an estimate
    // v6 (D-0027): the linker also judges know-how of the same video
    // v7 (D-0029): impact_assessor_source prompt (estimates for a whole video)
    // v8 (D-0031): P-010, a re-ingest duplicate is merged old → new without review
    // v9 (D-0037): page_summarizer prompt; the other prompts speak of sources, not only videos
    // v10 (D-0040): knowledge_answerer receives verified / freshness labels on know-how
    // v11 (D-0041): impact_assessor prompts incorporate past execution outcomes and calibration lessons
    // v12 (D-0045): summarizer prompts support Markdown tables and Mermaid diagrams for summaries and know-how
    // v13 (D-0049): market_research genre adds dedicated extraction perspective for solopreneur market research
    // v14 (D-0050): MarketBriefGenerator prompt for theme-level solopreneur market research briefs
    'prompt_version' => 'v14',

];
