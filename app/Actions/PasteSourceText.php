<?php

namespace App\Actions;

use App\Models\Source;
use App\Models\User;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\Ingest\IngestPipeline;
use App\Services\Web\WebPageClient;
use DomainException;

/**
 * Takes the text a human copied from a page the server cannot read (LLM chats, pages
 * behind a login) and ingests it instead of fetching the page (P-011, D-0037).
 */
class PasteSourceText
{
    public function __construct(
        private readonly DecisionRecorder $recorder,
        private readonly IngestPipeline $pipeline,
    ) {}

    /** @throws DomainException when the source takes no pasted text now, or the text is unusable */
    public function __invoke(Source $source, string $text, ?string $title = null, ?User $user = null): void
    {
        if (! $source->canAcceptPastedText()) {
            throw new DomainException('字幕を取得済みの動画には本文を貼り付けられません。');
        }

        $text = WebPageClient::normalizeText($text);
        $title = trim((string) $title);

        if ($text === '') {
            throw new DomainException('本文が空です。');
        }

        if (mb_strlen($text) > WebPageClient::MAX_TEXT_CHARS) {
            throw new DomainException(sprintf('本文が長すぎます（上限 %s 字）。必要な部分だけを貼り付けてください。', number_format(WebPageClient::MAX_TEXT_CHARS)));
        }

        $claimed = Source::whereKey($source->id)
            ->whereNotIn('status', Source::RUNNING_STATUSES)
            ->update(['status' => 'queued', 'error' => null, 'pasted_text' => $text, ...($title !== '' ? ['title' => mb_substr($title, 0, 250)] : [])]);

        if ($claimed === 0) {
            throw new DomainException('処理中です。終わってからもう一度貼り付けてください。');
        }

        $source->refresh();

        $this->recorder->record(
            action: 'content.paste',
            actorType: 'job',
            actorId: self::class,
            subject: $source,
            rationale: sprintf('人間が%s「%s」の本文（%d 字）を貼り付けたため、これを取り込む（P-011）。', $source->kindLabel(), $source->label(), mb_strlen($text)),
            outcome: 'applied',
            inputs: ['url' => $source->url, 'chars' => mb_strlen($text), 'submitted_by' => $user?->id],
            policyIds: ['P-011'],
        );

        $this->pipeline->dispatch($source);
    }
}
