<?php

namespace App\Jobs\Ingest;

use App\Jobs\Ingest\Concerns\IngestStep;
use App\Models\Source;
use App\Services\ContextGraph\DecisionRecorder;
use App\Services\Ingest\TextLineSplitter;
use App\Services\Web\WebPageClient;
use App\Services\Web\WebPageException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;

/**
 * Step 1 for web pages and LLM chats: the text a human pasted, or else the fetched page
 * (contextGraph.md §4.2, P-011). Writes {workDir}/lines.json like FetchTranscriptJob.
 */
class FetchPageJob implements ShouldQueue
{
    use Dispatchable, IngestStep, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Source $source) {}

    public function handle(WebPageClient $web, TextLineSplitter $splitter, DecisionRecorder $recorder): void
    {
        $source = $this->source;
        $this->start($source, 'fetching');

        $pasted = $source->pasted_text !== null;
        $truncated = false;

        if ($pasted) {
            $text = $source->pasted_text;
        } else {
            try {
                $page = $web->fetch($source->url);
            } catch (WebPageException $e) {
                if ($e->temporary) {
                    throw $e; // retried by the queue
                }

                $this->giveUp($source, $e, $recorder);

                return;
            }

            [$text, $truncated] = [$page->text, $page->truncated];

            $source->update([
                'title' => $page->title,
                'channel' => $page->siteName,
                'published_at' => $page->publishedAt,
                'metadata' => ['description' => mb_substr((string) $page->description, 0, 2000), 'image_url' => $page->imageUrl],
            ]);
        }

        $lines = $splitter->split($text);
        File::ensureDirectoryExists(self::workDir($source));
        File::put(self::workDir($source).'/lines.json', json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $source->update(['transcript_kind' => $pasted ? 'pasted' : 'page']);

        $recorder->record(
            action: 'content.select',
            actorType: 'job',
            actorId: self::class,
            subject: $source,
            rationale: sprintf(
                '%s（%d 字、%d 行）。%s',
                $pasted ? '人間が貼り付けた本文があるため、ページは取得せずにそれを使った' : 'ページを取得し、本文を取り出した',
                mb_strlen($text),
                count($lines),
                $truncated ? sprintf('長いため先頭の %d 字だけを使った。', WebPageClient::MAX_TEXT_CHARS) : '',
            ),
            outcome: 'applied',
            inputs: ['url' => $source->url, 'origin' => $pasted ? 'pasted' : 'page', 'chars' => mb_strlen($text), 'truncated' => $truncated],
            policyIds: ['P-011'],
        );
    }

    /** The page cannot be read: wait for pasted text when that would help, otherwise fail. */
    private function giveUp(Source $source, WebPageException $e, DecisionRecorder $recorder): void
    {
        $recorder->record(
            action: 'content.select',
            actorType: 'job',
            actorId: self::class,
            subject: $source,
            rationale: 'ページの本文を取得できなかった: '.$e->getMessage(),
            outcome: 'skipped',
            inputs: ['url' => $source->url, 'needs_paste' => $e->needsPaste],
            policyIds: ['P-011'],
        );

        $this->stopChain($source, $e->getMessage());

        if ($e->needsPaste) {
            $source->update(['status' => 'needs_text']);
        }
    }
}
