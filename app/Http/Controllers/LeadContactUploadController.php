<?php

namespace App\Http\Controllers;

use App\Models\SalesforceContact;
use App\Models\SalesforceLead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class LeadContactUploadController extends Controller
{
    public function index()
    {
        return view('leads_contacts.upload');
    }

    public function downloadTemplate()
    {
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="lead_contact_upload_template.csv"',
        ];

        $callback = function () {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Category', 'FirstName', 'LastName', 'Email', 'Country', 'Type']);
            fputcsv($handle, ['Buyer', 'Amy', 'Jordan', 'info@salesforce.com', 'United States', 'Lead']);
            fputcsv($handle, ['Supplier', 'Ayaan', 'Nurul', 'ayaanresources@gmail.com', 'Malaysia', 'Contact']);
            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function upload(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt,xlsx|max:10240',
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());

        try {
            $rows = $ext === 'xlsx'
                ? $this->parseXlsx($file->getRealPath())
                : $this->parseCsv($file->getRealPath());
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to parse file: ' . $e->getMessage());
        }

        if (count($rows) < 2) {
            return back()->with('error', 'The uploaded file is empty or missing data rows.');
        }

        // Normalize headers
        $rawHeaders = array_map(fn ($h) => strtolower(trim((string) $h)), $rows[0]);
        $required = ['category', 'firstname', 'lastname', 'email', 'country', 'type'];
        $colMap = [];

        foreach ($required as $col) {
            $idx = array_search($col, $rawHeaders, true);
            if ($idx === false) {
                return back()->with('error', "Missing required column: {$col}. Expected columns: Category, FirstName, LastName, Email, Country, Type.");
            }
            $colMap[$col] = $idx;
        }

        $user = Auth::user();
        $leadsCount = 0;
        $contactsCount = 0;
        $skippedCount = 0;

        foreach (array_slice($rows, 1) as $row) {
            $email = trim((string) ($row[$colMap['email']] ?? ''));
            $type = strtolower(trim((string) ($row[$colMap['type']] ?? '')));

            if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skippedCount++;
                continue;
            }

            $category = trim((string) ($row[$colMap['category']] ?? ''));
            $firstName = trim((string) ($row[$colMap['firstname']] ?? ''));
            $lastName = trim((string) ($row[$colMap['lastname']] ?? ''));
            $country = trim((string) ($row[$colMap['country']] ?? ''));
            $fullName = trim($firstName . ' ' . $lastName) ?: $email;

            if ($type === 'contact') {
                $existing = SalesforceContact::where('email', $email)->first();
                if ($existing) {
                    $existing->update([
                        'lead_type' => $category ?: $existing->lead_type,
                        'first_name' => $firstName ?: $existing->first_name,
                        'last_name' => $lastName ?: $existing->last_name,
                        'name' => $fullName,
                        'mailing_country' => $country ?: $existing->mailing_country,
                        'type' => 'Contact',
                    ]);
                } else {
                    SalesforceContact::create([
                        'salesforce_id' => 'LOCAL_CONTACT_' . Str::uuid(),
                        'lead_type' => $category ?: null,
                        'first_name' => $firstName ?: null,
                        'last_name' => $lastName ?: null,
                        'name' => $fullName,
                        'email' => $email,
                        'mailing_country' => $country ?: null,
                        'type' => 'Contact',
                        'owner_name' => $user?->name ?? $user?->username,
                        'owner_email' => $user?->email,
                    ]);
                }
                $contactsCount++;
            } else {
                // Default to Lead when Type is "Lead" (or unspecified)
                $existing = SalesforceLead::where('email', $email)->first();
                if ($existing) {
                    $existing->update([
                        'lead_type' => $category ?: $existing->lead_type,
                        'first_name' => $firstName ?: $existing->first_name,
                        'last_name' => $lastName ?: $existing->last_name,
                        'name' => $fullName,
                        'country' => $country ?: $existing->country,
                        'type' => $type === 'lead' ? 'Lead' : ($row[$colMap['type']] ?: 'Lead'),
                    ]);
                } else {
                    SalesforceLead::create([
                        'salesforce_id' => 'LOCAL_LEAD_' . Str::uuid(),
                        'lead_type' => $category ?: null,
                        'first_name' => $firstName ?: null,
                        'last_name' => $lastName ?: null,
                        'name' => $fullName,
                        'email' => $email,
                        'country' => $country ?: null,
                        'type' => $type === 'lead' ? 'Lead' : ($row[$colMap['type']] ?: 'Lead'),
                        'owner_name' => $user?->name ?? $user?->username,
                        'owner_email' => $user?->email,
                    ]);
                }
                $leadsCount++;
            }
        }

        return back()->with('success', "Upload complete: {$leadsCount} Lead(s) and {$contactsCount} Contact(s) imported" . ($skippedCount ? " ({$skippedCount} skipped due to invalid/empty email)." : '.'));
    }

    private function parseCsv(string $path): array
    {
        $rows = [];
        if (($handle = fopen($path, 'r')) !== false) {
            $isFirstRow = true;
            while (($data = fgetcsv($handle)) !== false) {
                $cleaned = array_map(fn ($v) => $this->normalizeUtf8((string) $v), $data);
                if ($isFirstRow && isset($cleaned[0])) {
                    $cleaned[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cleaned[0]) ?? $cleaned[0];
                    $isFirstRow = false;
                }
                if (count(array_filter($cleaned, fn ($v) => trim($v) !== '')) > 0) {
                    $rows[] = $cleaned;
                }
            }
            fclose($handle);
        }
        return $rows;
    }

    /**
     * Ensure imported cell text is valid UTF-8 so JSON serialization never fails.
     */
    private function normalizeUtf8(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $converted = @mb_convert_encoding($value, 'UTF-8', 'Windows-1252, ISO-8859-1, UTF-8');
        if (is_string($converted) && mb_check_encoding($converted, 'UTF-8')) {
            return $converted;
        }

        $stripped = @iconv('UTF-8', 'UTF-8//IGNORE', $value);

        return is_string($stripped) ? $stripped : '';
    }

    private function parseXlsx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Unable to open XLSX archive.');
        }

        $sharedStrings = [];
        if (($ssXml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $ss = simplexml_load_string($ssXml);
            if ($ss && isset($ss->si)) {
                foreach ($ss->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } elseif (isset($si->r)) {
                        $text = '';
                        foreach ($si->r as $r) {
                            $text .= (string) ($r->t ?? '');
                        }
                        $sharedStrings[] = $text;
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        if ($sheetXml === false) {
            throw new \RuntimeException('No worksheet found in XLSX file.');
        }

        $sheet = simplexml_load_string($sheetXml);
        $rows = [];

        if ($sheet && isset($sheet->sheetData->row)) {
            foreach ($sheet->sheetData->row as $rowNode) {
                $row = [];
                foreach ($rowNode->c as $cell) {
                    $ref = (string) $cell['r'];
                    $colLetters = preg_replace('/[0-9]+/', '', $ref);
                    $colIdx = $this->colLettersToIndex($colLetters);
                    $type = (string) $cell['t'];

                    if ($type === 's') {
                        $val = $sharedStrings[(int) $cell->v] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $val = (string) ($cell->is->t ?? '');
                    } else {
                        $val = (string) ($cell->v ?? '');
                    }

                    while (count($row) < $colIdx) {
                        $row[] = '';
                    }
                    $row[$colIdx] = $val;
                }
                if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) > 0) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    private function colLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return max(0, $index - 1);
    }
}
