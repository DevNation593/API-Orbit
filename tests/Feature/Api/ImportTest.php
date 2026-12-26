<?php

use App\Models\Contact;
use App\Models\ImportBatch;
use App\Models\Organization;
use App\Services\TabularFileParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake((string) config('filesystems.default'));
    $this->client = $this->createTenantUser();
    $this->import = function (string $entity, string $csv): array {
        $this->withToken($this->client['token'])
            ->withHeader('X-Tenant-ID', (string) $this->client['tenant']->id)
            ->post('/api/v1/imports', [
                'entity_type' => $entity,
                'file' => UploadedFile::fake()->createWithContent('import.csv', $csv),
            ], ['Accept' => 'application/json'])
            ->assertAccepted();

        return ImportBatch::withoutGlobalScopes()->sole()->summary;
    };
});

it('keeps XLSX values in their column when cells are empty', function (): void {
    $sheet = '<worksheet><sheetData>'
        .'<row r="1"><c r="A1" t="str"><v>first_name</v></c><c r="B1" t="str"><v>last_name</v></c><c r="C1" t="str"><v>email</v></c></row>'
        .'<row r="2"><c r="A2" t="str"><v>Ana</v></c><c r="C2" t="str"><v>ana@example.com</v></c></row>'
        .'<row r="3"><c r="A3"/></row>'
        .'<row r="4"><c r="A4" t="inlineStr"><is><t>Eva</t></is></c></row>'
        .'</sheetData></worksheet>';
    $file = tempnam(sys_get_temp_dir(), 'xlsx-test-');
    $zip = new ZipArchive;
    $zip->open($file, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->close();
    $disk = (string) config('filesystems.default');
    Storage::disk($disk)->put('import.xlsx', file_get_contents($file));
    unlink($file);

    $rows = iterator_to_array((new TabularFileParser)->rows($disk, 'import.xlsx', 'xlsx'), false);

    expect($rows)->toBe([
        ['first_name' => 'Ana', 'last_name' => null, 'email' => 'ana@example.com'],
        ['first_name' => 'Eva', 'last_name' => null, 'email' => null],
    ]);
});

it('rejects invalid contact rows and imports the valid ones', function (): void {
    $summary = ($this->import)('contacts', "first_name,email,status\nAna,not-an-email,\nEva,eva@example.com,\n,nobody@example.com,\n");

    expect($summary['processed'])->toBe(1)
        ->and($summary['failed'])->toBe(2)
        ->and(array_column($summary['errors'], 'row'))->toBe([2, 4])
        ->and($summary['errors'][0]['message'])->toContain('email')
        ->and($summary['errors'][1]['message'])->toContain('first name');
    $contact = Contact::withoutGlobalScopes()->sole();
    expect($contact->email)->toBe('eva@example.com')->and($contact->status)->toBe('active');
});

it('requires a name to import organizations', function (): void {
    $summary = ($this->import)('organizations', "name,website\n,https://a.example.com\nAcme,https://acme.example.com\n");

    expect($summary['processed'])->toBe(1)->and($summary['failed'])->toBe(1)
        ->and(Organization::withoutGlobalScopes()->sole()->name)->toBe('Acme');
});

it('rejects lead scores outside the allowed range', function (): void {
    $summary = ($this->import)('leads', "first_name,score\nAna,500\nEva,50\n");

    expect($summary['processed'])->toBe(1)->and($summary['failed'])->toBe(1);
});
