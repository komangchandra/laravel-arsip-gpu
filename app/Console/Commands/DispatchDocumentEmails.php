<?php

namespace App\Console\Commands;

use App\Jobs\SendDocumentWorkflowEmail;
use App\Models\DocumentEmailEvent;
use Illuminate\Console\Command;

class DispatchDocumentEmails extends Command
{
    protected $signature = 'documents:dispatch-emails {--retry= : ID kejadian gagal yang hendak dicoba ulang}';

    protected $description = 'Antrekan email dokumen yang tertunda atau ulangi satu kejadian gagal';

    public function handle(): int
    {
        if (! config('document_notifications.enabled')) {
            DocumentEmailEvent::where('status', 'pending')->update(['status' => 'skipped', 'reason' => 'disabled']);
            $this->info('Notifikasi nonaktif; kejadian tertunda dilewati permanen.');

            return self::SUCCESS;
        }

        if ($id = $this->option('retry')) {
            $event = DocumentEmailEvent::find($id);
            if (! $event || $event->status !== 'failed' || ! config('document_notifications.enabled')) {
                $this->error('ID harus menunjuk kejadian gagal dan notifikasi harus aktif.');

                return self::FAILURE;
            }
            $event->update(['status' => 'pending', 'reason' => null]);
        }

        DocumentEmailEvent::where('status', 'pending')
            ->when($id, fn ($query) => $query->whereKey($id))
            ->chunkById(100, function ($events): void {
                foreach ($events as $event) {
                    SendDocumentWorkflowEmail::dispatch($event->id);
                }
            });

        $this->info('Kejadian email tertunda telah diperiksa.');

        return self::SUCCESS;
    }
}
