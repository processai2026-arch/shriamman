<?php
declare(strict_types=1);

use App\Ai\DocumentPrivacy;
use App\Ai\Documents;
use App\Ai\Drafts;
use App\Ai\ModelRouter;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpError;
use App\Domain\Purchase;

require __DIR__ . '/../src/bootstrap.php';

function verify(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function refuses(callable $action, int $status, string $words): void
{
    try {
        $action();
    } catch (HttpError $e) {
        verify($e->status === $status && str_contains($e->getMessage(), $words), "Expected $status and $words, got {$e->status}: {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Expected refusal: $words");
}

function masters(): array
{
    $suffix = bin2hex(random_bytes(4));
    $partyName = "Fictional Lentil Mill $suffix";
    $party = DB::insert('ledgers', ['name' => $partyName, 'party_name' => $partyName,
        'group_id' => DB::value("SELECT id FROM ledger_groups WHERE name = 'Sundry Creditors'")]);
    $commodity = "lentil$suffix";
    $item = DB::insert('stock_items', ['name' => "Invented red lentil $suffix", 'kind' => 'raw', 'commodity' => $commodity,
        'grade' => 'FAQ', 'pack_kg' => 30, 'unit_id' => DB::value('SELECT MIN(id) FROM units')]);
    return [$party, $partyName, $item, $commodity];
}

function document(string $type, array $fields): int
{
    $voice = $type === 'voice_note';
    return DB::insert('documents', ['doc_type' => $type, 'status' => 'read', 'fields' => $fields,
        'original_name' => $voice ? 'Invented call.mp3' : 'Invented register.jpg',
        'mime' => $voice ? 'audio/mpeg' : 'image/jpeg', 'file_path' => 'scenario/unused',
        'sha256' => bin2hex(random_bytes(32)), 'uploaded_by' => Auth::id()]);
}

function routeToScripted(string $task): void
{
    $id = (int)DB::value("SELECT m.id FROM ai_models m JOIN ai_providers p ON p.id = m.provider_id WHERE p.key = 'scripted'");
    verify($id > 0, 'The seeded scripted model is missing');
    DB::exec('UPDATE ai_routes SET model_ids = ? WHERE task = ?', [DB::arr([$id]), $task]);
}

function counts(): array
{
    return array_map(fn($table) => (int)DB::value("SELECT COUNT(*) FROM $table"), ['purchase_orders', 'loads', 'vouchers', 'stock_moves']);
}

Auth::actAs('owner');
$db = DB::pdo();
$db->beginTransaction();
$failures = 0;

function scenario(string $name, callable $action): void
{
    global $failures;
    DB::exec('SAVEPOINT capture_scenario');
    try {
        $action();
        echo "PASS $name\n";
    } catch (Throwable $error) {
        $failures++;
        echo "FAIL $name: {$error->getMessage()}\n";
    } finally {
        DB::exec('ROLLBACK TO SAVEPOINT capture_scenario');
        DB::exec('RELEASE SAVEPOINT capture_scenario');
    }
}

try {
    scenario('1. 40 MB audio is accepted and a 40 MB image is refused', function () {
        $size = 40 * 1024 * 1024;
        $storage = sys_get_temp_dir() . '/amman-capture-' . bin2hex(random_bytes(8));
        $previousStorage = getenv('STORAGE_DIR');
        putenv("STORAGE_DIR=$storage");
        $paths = [];
        try {
            $make = function (string $name, string $header) use ($size, &$paths): array {
                $path = tempnam(sys_get_temp_dir(), 'amman-e-');
                if ($path === false) throw new RuntimeException('Could not create test file');
                $paths[] = $path;
                $file = fopen($path, 'r+b');
                if (!$file) throw new RuntimeException('Could not open test file');
                try {
                    verify(fwrite($file, $header) === strlen($header) && ftruncate($file, $size), 'Could not write test file');
                } finally {
                    fclose($file);
                }
                return ['name' => $name, 'tmp_name' => $path, 'size' => $size, 'error' => UPLOAD_ERR_OK];
            };
            $audio = $make('Invented 40 MB call.mp3', 'ID3' . random_bytes(12));
            $image = $make('Invented 40 MB photo.png', "\x89PNG\r\n\x1A\n");
            DocumentPrivacy::save(['mode' => 'off']);
            $uploaded = Documents::upload($audio, null, null);
            $row = DB::one('SELECT size_bytes, file_path FROM documents WHERE id = ?', [$uploaded['id']]);
            $paths[] = storage_path($row['file_path']);
            verify($uploaded['doc_type'] === 'voice_note' && (int)$row['size_bytes'] === $size
                && filesize(end($paths)) === $size, 'Audio was not stored at full size');
            verify(str_contains($uploaded['error'] ?? '', 'AI is off'), 'Audio upload did not show the privacy decision');
            refuses(fn() => Documents::upload($image, null, null, 'upload', 'general'), 413, '15 MB');
        } finally {
            foreach ($paths as $path) if (is_file($path)) unlink($path);
            foreach ([date('Y/m'), date('Y'), ''] as $folder) {
                $dir = rtrim($storage . '/docs/' . $folder, '/');
                if (is_dir($dir)) rmdir($dir);
            }
            if (is_dir($storage)) rmdir($storage);
            putenv($previousStorage === false ? 'STORAGE_DIR' : "STORAGE_DIR=$previousStorage");
        }
    });

    scenario('2. Review a call transcript and save only a draft deal', function () {
        [$party, $name, $item] = masters();
        // Give the invented raw item the same commodity and grade as the call.
        DB::update('stock_items', $item, ['commodity' => 'Urad', 'grade' => 'Machine cleaned']);
        $transcript = "$name: 12 tons machine cleaned urad, rate 9000 per qtl, Theni delivery, against LR.";
        $doc = document('voice_note', ['transcript' => $transcript]);
        routeToScripted('extract_entities');
        DocumentPrivacy::save(['mode' => 'any', 'accept' => true]);
        $before = counts();
        $review = Drafts::fromDocument($doc);
        $f = $review['fields'];
        verify((int)$f['party_ledger_id'] === $party && (float)$f['qty_input'] === 12.0 && $f['qty_unit'] === 'ton'
            && $f['qty_kg'] === 12000.0 && $f['rate_input'] === 9000.0 && $f['rate_unit'] === 'qtl'
            && $f['delivery_place'] === 'theni' && $f['payment_terms'] === 'against_lr', 'Call terms did not match the transcript');
        verify(($review['evidence']['rate_input'] ?? '') === 'rate 9000 per qtl', 'Missing rate words');
        verify(counts() === $before, 'Review wrote a business record');
        // The chosen item can be edited in the review.
        $f['item_id'] = $item;
        [$deal] = Drafts::save($doc, [['row' => 0, 'fields' => $f]]);
        verify($deal['status'] === 'draft' && $deal['source'] === 'voice' && (int)$deal['voice_document_id'] === $doc
            && $deal['cd_percent'] === null, 'The saved draft lost its source or blank cash discount');
        verify(counts() === [$before[0] + 1, $before[1], $before[2], $before[3]], 'Saving the draft made other business records');
        verify(Purchase::checklistBlocks((int)$deal['id']) !== [], 'The draft could post without its checklist');
        refuses(fn() => Purchase::setChecklist((int)$deal['id'], null, null), 422, 'Cash discount');
        [$again] = Drafts::save($doc, [['row' => 0, 'fields' => $f]]);
        verify($again['id'] === $deal['id'] && counts()[0] === $before[0] + 1, 'Retry created a second deal');
        Purchase::update((int)$deal['id'], ['cd_percent' => 0], null);
        verify(Purchase::setChecklist((int)$deal['id'], null, null)['status'] === 'open', 'A complete confirmed draft did not open');
    });

    scenario('3. Register proposes two drafts, flags the matching deal and leaves struck rows unticked', function () {
        [$party, $name, $item, $commodity] = masters();
        $date = '2031-03-14';
        $existing = Purchase::create(['party_ledger_id' => $party, 'item_id' => $item, 'order_date' => $date,
            'qty_kg' => 25000, 'rate_input' => 8250, 'rate_unit' => 'qtl']);
        $base = ['date' => $date, 'party' => $name, 'commodity' => $commodity, 'grade' => 'FAQ', 'delivery_time' => 'Morning', 'payment_time' => 'Friday'];
        $doc = document('purchase_register', ['rows' => [
            $base + ['qty' => 1, 'qty_unit' => 'boxes', 'rate' => 82.5, 'rate_unit' => 'kg', 'cancelled' => false],
            $base + ['qty' => 50, 'qty_unit' => 'bags', 'rate' => 86, 'rate_unit' => 'kg', 'cancelled' => false],
            $base + ['qty' => 25, 'qty_unit' => 'tons', 'rate' => 85, 'rate_unit' => 'kg', 'cancelled' => true],
        ]]);
        $before = counts();
        $rows = Drafts::fromDocument($doc)['rows'];
        $selected = array_values(array_filter($rows, fn($row) => $row['selected']));
        verify(count($rows) === 3 && count($selected) === 2 && !$rows[2]['selected'], 'The selection did not follow the strike-through');
        verify((int)$rows[0]['duplicate']['id'] === (int)$existing['id'] && $rows[1]['duplicate'] === null, 'Duplicate check did not compare normalized quantities and rates');
        verify(counts() === $before, 'Review saved a draft');
        $deals = Drafts::save($doc, $selected);
        verify(count($deals) === 2 && $deals[0]['status'] === 'draft' && $deals[1]['status'] === 'draft'
            && (float)$deals[1]['qty_kg'] === 1500.0 && str_contains($deals[1]['note'], 'Friday'), 'Selected rows did not save as drafts with their figures');
        verify(counts() === [$before[0] + 2, $before[1], $before[2], $before[3]], 'Register save made other business records');
    });

    scenario('4. Off refuses OCR and Paid AI only skips free models', function () {
        routeToScripted('ocr_document');
        routeToScripted('voice_transcribe');
        $req = ['messages' => [['role' => 'user', 'parts' => [['text' => 'Invented test document']]]]];
        DocumentPrivacy::save(['mode' => 'off']);
        refuses(fn() => ModelRouter::call('ocr_document', $req, ['vision' => true]), 422, 'Enter the figures by hand');
        $privacy = DocumentPrivacy::save(['mode' => 'paid', 'accept' => true]);
        verify((int)$privacy['accepted_by'] === Auth::id() && !empty($privacy['accepted_at']), 'Owner acceptance was not saved');
        $calls = (int)DB::value('SELECT COUNT(*) FROM ai_model_calls');
        refuses(fn() => ModelRouter::call('ocr_document', $req, ['vision' => true]), 503, 'No paid model');
        refuses(fn() => ModelRouter::call('voice_transcribe', $req, ['audio' => true]), 503, 'No paid model');
        refuses(fn() => ModelRouter::call('ocr_document', $req + ['bank_page' => true], ['vision' => true]), 422, 'Send this one');
        verify((int)DB::value('SELECT COUNT(*) FROM ai_model_calls') === $calls, 'A free model was called in Paid AI only mode');
    });
} finally {
    if ($db->inTransaction()) $db->rollBack();
}

exit($failures ? 1 : 0);
