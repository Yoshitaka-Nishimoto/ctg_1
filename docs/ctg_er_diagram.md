# `ctg_1` データベース ER 図

- **対象データベース**: PostgreSQL `ctg_1`（`public` スキーマ・全 24 テーブル）
- **テーブル詳細定義**: [ctg_tabls.md](ctg_tabls.md)

---

## 1. コアドメイン ER 図（コンテキストグラフ・評価・学習・AI 運用）

```mermaid
erDiagram
    users ||--o{ sources : "submitted_by"
    users ||--o{ knowhows : "verified_by"
    users ||--o{ assessments : "requested_by"
    users ||--o{ assessment_outcomes : "recorded_by"
    users ||--o{ ai_settings : "updated_by"

    sources ||--o{ transcript_segments : "source_id (CASCADE)"
    sources ||--o{ summaries : "source_id (CASCADE)"
    sources ||--o{ knowhows : "source_id"
    sources ||--o{ assessments : "source_id"

    knowhows o|--o{ knowhows : "merged_into_id"

    decision_traces o|--o{ decision_traces : "parent_trace_id"
    decision_traces ||--o{ relation_types : "proposed_by_trace_id"
    decision_traces ||--o{ graph_edges : "decision_trace_id"
    decision_traces ||--o{ assessments : "review_trace_id / decision_trace_id"
    decision_traces ||--o{ assessment_outcomes : "decision_trace_id"

    relation_types ||--o{ graph_edges : "relation -> key"

    assessments ||--o{ assessment_outcomes : "assessment_id (CASCADE)"

    users {
        bigint id PK
        varchar name
        varchar email UK
    }

    sources {
        bigint id PK
        text url UK
        varchar video_id UK
        varchar kind
        varchar genre
        text title
        varchar transcript_kind
        varchar status
        bigint submitted_by FK
    }

    transcript_segments {
        bigint id PK
        bigint source_id FK
        int seq
        numeric start_sec
        numeric end_sec
        text text
        vector embedding
    }

    summaries {
        bigint id PK
        bigint source_id FK
        int version
        text tldr
        text body_md
        boolean is_current
        varchar model
        varchar prompt_version
    }

    knowhows {
        bigint id PK
        bigint source_id FK
        varchar title
        text body
        text diagram_mermaid
        varchar visual_path
        varchar category
        varchar status
        bigint merged_into_id FK
        vector embedding
        timestamptz verified_at
        bigint verified_by FK
        date stale_after
    }

    concepts {
        bigint id PK
        varchar name
        varchar normalized_name UK
        varchar kind
        vector embedding
    }

    relation_types {
        varchar key PK
        varchar label_ja
        boolean directed
        varchar status
        bigint proposed_by_trace_id FK
        int usage_count
    }

    graph_edges {
        bigint id PK
        varchar from_type
        bigint from_id
        varchar to_type
        bigint to_id
        varchar relation FK
        real weight
        bigint decision_trace_id FK
        varchar status
    }

    decision_traces {
        bigint id PK
        varchar action
        varchar actor_type
        varchar subject_type
        bigint subject_id
        jsonb inputs
        text rationale
        varchar outcome
        bigint parent_trace_id FK
        boolean is_precedent
        vector embedding
        timestamptz created_at
    }

    assessments {
        bigint id PK
        bigint review_trace_id FK
        bigint source_id FK
        varchar aspect
        varchar status
        text summary
        bigint decision_trace_id FK
        bigint requested_by FK
    }

    assessment_outcomes {
        bigint id PK
        bigint assessment_id FK
        varchar verdict
        numeric predicted_value
        numeric actual_value
        real variance_pct
        text lessons
        date observed_at
        bigint decision_trace_id FK
        bigint recorded_by FK
    }

    ai_usage_logs {
        bigint id PK
        varchar provider
        varchar model
        varchar feature
        int input_tokens
        int output_tokens
        numeric estimated_cost
        boolean succeeded
        timestamptz created_at
    }

    ai_settings {
        varchar key PK
        text value
        bigint updated_by FK
    }
```

---

## 2. ポリモーフィック関連（MorphMap）

外部キー制約ではなく、`AppServiceProvider` の `Relation::enforceMorphMap()` によって論理的に結合される関連です。

```mermaid
flowchart LR
    GE["graph_edges<br/>(from_type/from_id, to_type/to_id)"]
    DT["decision_traces<br/>(subject_type/subject_id)"]

    S["sources ('source')"]
    SM["summaries ('summary')"]
    K["knowhows ('knowhow')"]
    C["concepts ('concept')"]
    U["users ('user')"]

    GE -.-> S
    GE -.-> SM
    GE -.-> K
    GE -.-> C

    DT -.-> S
    DT -.-> SM
    DT -.-> K
    DT -.-> C
    DT -.-> U
```

---

## 3. 認証・Laravel 基盤テーブル ER 図

```mermaid
erDiagram
    users ||--o{ passkeys : "user_id (CASCADE)"
    users ||--o{ sessions : "user_id"
    agent_conversations ||--o{ agent_conversation_messages : "conversation_id"

    users {
        bigint id PK
        varchar name
        varchar email UK
    }
    passkeys {
        bigint id PK
        bigint user_id FK
        varchar credential_id UK
    }
    sessions {
        varchar id PK
        bigint user_id
        int last_activity
    }
    password_reset_tokens {
        varchar email PK
        varchar token
    }
    agent_conversations {
        varchar id PK
        varchar participant_type
        bigint participant_id
        varchar title
    }
    agent_conversation_messages {
        varchar id PK
        varchar conversation_id
        varchar agent
        varchar role
    }
    jobs {
        bigint id PK
        varchar queue
        smallint attempts
    }
    job_batches {
        varchar id PK
        varchar name
        int total_jobs
    }
    failed_jobs {
        bigint id PK
        varchar uuid UK
        varchar queue
    }
```

---

## 4. 外部キー制約一覧（実 DB: 全 19 件）

| 参照元テーブル | 参照元カラム | 参照先 | ON DELETE |
|---|---|---|---|
| `ai_settings` | `updated_by` | `users.id` | `SET NULL` |
| `assessment_outcomes` | `assessment_id` | `assessments.id` | `CASCADE` |
| `assessment_outcomes` | `decision_trace_id` | `decision_traces.id` | `NO ACTION` |
| `assessment_outcomes` | `recorded_by` | `users.id` | `SET NULL` |
| `assessments` | `decision_trace_id` | `decision_traces.id` | `NO ACTION` |
| `assessments` | `requested_by` | `users.id` | `NO ACTION` |
| `assessments` | `review_trace_id` | `decision_traces.id` | `NO ACTION` |
| `assessments` | `source_id` | `sources.id` | `NO ACTION` |
| `decision_traces` | `parent_trace_id` | `decision_traces.id` | `NO ACTION` |
| `graph_edges` | `decision_trace_id` | `decision_traces.id` | `NO ACTION` |
| `graph_edges` | `relation` | `relation_types.key` | `NO ACTION` |
| `knowhows` | `merged_into_id` | `knowhows.id` | `SET NULL` |
| `knowhows` | `source_id` | `sources.id` | `NO ACTION` |
| `knowhows` | `verified_by` | `users.id` | `SET NULL` |
| `passkeys` | `user_id` | `users.id` | `CASCADE` |
| `relation_types` | `proposed_by_trace_id` | `decision_traces.id` | `NO ACTION` |
| `sources` | `submitted_by` | `users.id` | `SET NULL` |
| `summaries` | `source_id` | `sources.id` | `CASCADE` |
| `transcript_segments` | `source_id` | `sources.id` | `CASCADE` |
