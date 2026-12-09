<?php

namespace App\Filament\Support;

use App\Services\Tickets\TicketService;
use Filament\Forms\Components\FileUpload;

class Attachments
{
    /** MikroTik configs (.rsc) and the like. */
    private const TEXT_FILES = ['rsc', 'cfg', 'conf', 'log', 'txt', 'ini'];

    public static function field(string $label = 'Photos or screenshots'): FileUpload
    {
        return FileUpload::make('attachments')
            ->label($label)
            ->helperText('You can also paste a screenshot. Up to 10 files.')
            ->placeholder('<span class="filepond--label-action">Tap to add photos or files</span> or drop them here')
            ->multiple()
            ->appendFiles()
            ->pasteable()
            ->panelLayout('grid')
            ->disk(TicketService::ATTACHMENT_DISK)
            ->directory(TicketService::ATTACHMENT_DIR)
            ->visibility('private')
            // Otherwise someone could ask for any private file by its path.
            ->preventFilePathTampering()
            ->storeFileNamesIn('attachment_names')
            // Browsers don't recognize configs and logs as text, so they are named too.
            ->acceptedFileTypes([...TicketService::ATTACHMENT_TYPES, ...array_map(fn (string $type) => ".{$type}", self::TEXT_FILES)])
            ->mimeTypeMap(array_fill_keys(self::TEXT_FILES, 'text/plain'))
            ->maxSize(10240)
            ->maxFiles(10)
            // Shrunk on the phone before sending, so proofs upload quickly on a weak signal.
            ->automaticallyResizeImagesMode('contain')
            ->automaticallyResizeImagesToWidth('1600')
            ->automaticallyResizeImagesToHeight('1600')
            ->imageResizeUpscale(false);
    }

    /** @return array<string, string> stored path => original name */
    public static function from(array $data): array
    {
        return collect($data['attachments'] ?? [])
            ->mapWithKeys(fn (string $path) => [$path => mb_substr($data['attachment_names'][$path] ?? basename($path), 0, 255)])
            ->all();
    }
}
