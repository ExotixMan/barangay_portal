<?php

namespace App\Services;

use App\Models\AdminUser;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;
use ZipArchive;

class DocumentTemplateStorageService
{
    private const MIME_DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const CERTIFICATES = [
        'clearance' => [
            'label' => 'Barangay Clearance',
            'filename' => 'Clearance_Template.docx',
            'icon' => 'fas fa-file-contract',
            'description' => 'Used when generating barangay clearance documents.',
        ],
        'indigency' => [
            'label' => 'Certificate of Indigency',
            'filename' => 'Indigency_Template.docx',
            'icon' => 'fas fa-file-invoice',
            'description' => 'Used when generating indigency certificates.',
        ],
        'residency' => [
            'label' => 'Certificate of Residency',
            'filename' => 'Residency_Template.docx',
            'icon' => 'fas fa-house-user',
            'description' => 'Used when generating residency certificates.',
        ],
    ];

    public function __construct(private SupabaseStorageService $storage)
    {
    }

    public function path(string $filename): ?string
    {
        $filename = basename($filename);

        return $this->storage->materializePrivate(
            'private/document_templates/' . $filename,
            public_path('document_template/' . $filename)
        );
    }

    public function catalog(): array
    {
        $remote = [];
        if ($this->storage->configured()) {
            try {
                $remote = array_column($this->storage->listPrivateObjects('document_templates'), null, 'name');
            } catch (ConnectionException|RuntimeException $exception) {
                report($exception);
                $remote = null;
            }
        }

        return array_map(function (array $template) use ($remote) {
            if ($remote === null) {
                return $template + ['status' => 'Status unavailable', 'size' => '—', 'modified' => '—'];
            }

            $object = 'document_templates/'.$template['filename'];
            if (isset($remote[$object])) {
                $size = data_get($remote[$object], 'metadata.size');
                $modified = $remote[$object]['updated_at'] ?? null;
                return $template + [
                    'status' => 'Ready',
                    'size' => is_numeric($size) ? number_format($size / 1024, 1).' KB' : '—',
                    'modified' => $modified ? Carbon::parse($modified)->format('M d, Y h:i A') : '—',
                ];
            }

            $path = $this->storage->localPrivatePath('private/'.$object)
                ?? public_path('document_template/'.$template['filename']);

            return $template + (is_file($path) ? [
                'status' => 'Ready',
                'size' => number_format(filesize($path) / 1024, 1).' KB',
                'modified' => date('M d, Y h:i A', filemtime($path)),
            ] : ['status' => 'Missing', 'size' => '—', 'modified' => '—']);
        }, self::CERTIFICATES);
    }

    public function isWordDocument(UploadedFile $file): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($file->getPathname(), ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        $contentTypes = $zip->getFromName('[Content_Types].xml', 65536);
        $valid = $zip->locateName('word/document.xml') !== false
            && $contentTypes !== false
            && str_contains($contentTypes, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml');
        $zip->close();

        return $valid;
    }

    public function renderCertificate(string $type, Model $record, ?AdminUser $admin): TemplateProcessor
    {
        $template = self::CERTIFICATES[$type];
        $path = $this->path($template['filename']);
        abort_unless($path && is_file($path), 404, $template['label'].' Word template not found.');

        $name = implode(' ', array_filter([$record->first_name, $record->middle_name, $record->last_name, $record->suffix]));
        $staff = trim((string) $admin?->full_name) ?: trim(($admin?->first_name ?? '').' '.($admin?->last_name ?? ''));
        $staff = $staff ?: (trim((string) $admin?->username) ?: 'Barangay Staff');
        $date = Carbon::parse($record->created_at);
        $purpose = $record->purpose === 'other' ? $record->purpose_other : str_replace('_', ' ', $record->purpose ?? 'N/A');

        $processor = new TemplateProcessor($path);
        $escape = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);
        try {
            $processor->setValues([
                'SERVICE_TYPE' => $template['label'],
                'FULL_NAME' => mb_strtoupper($name),
                'ADDRESS' => mb_strtoupper($record->address ?? 'N/A'),
                'PURPOSE' => mb_strtoupper($purpose ?? 'N/A'),
                'DAY' => strtoupper($date->format('jS')),
                'MONTH' => strtoupper($date->format('F')),
                'YEAR' => $date->format('Y'),
                'STAFF_NAME' => mb_strtoupper($staff),
                'DATE_ISSUED' => $date->format('F d, Y'),
            ]);
        } finally {
            Settings::setOutputEscapingEnabled($escape);
        }

        return $processor;
    }

    public function store(UploadedFile $file, string $filename): string
    {
        $filename = basename($filename);
        $current = $this->path($filename);

        if ($current && is_file($current)) {
            $backupName = pathinfo($filename, PATHINFO_FILENAME)
                . '_backup_'
                . now()->format('Ymd_His')
                . '_' . Str::random(6)
                . '.docx';

            $contents = file_get_contents($current);
            if ($contents === false) {
                throw new RuntimeException('Could not read the current template for backup.');
            }

            $this->storage->storePrivateBytes(
                'document_templates/backups/' . $backupName,
                $contents,
                self::MIME_DOCX,
                false
            );
        }

        return $this->storage->storePrivateFileWithName(
            $file,
            'document_templates',
            $filename,
            true
        );
    }
}
