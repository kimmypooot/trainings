<?php

namespace App\Console\Commands;

use App\Models\LegacyCertificate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Copy OTRS's issued certificates into TRAINS, so they still verify once OTRS
 * is switched off.
 *
 * Reads two OTRS tables, newest first: `otrs_ccs_certificates`, the unified
 * repository every certificate kind was written to once it existed, and then
 * `otrs_certificates` for anything older that never made it across. Keyed on
 * the certificate number, so it is safe to run again — a second run updates
 * rather than duplicates, which is what lets it be run once now to rehearse
 * and once more at cut-over to catch what OTRS issued in between.
 *
 * Read-only on the OTRS side. Point `OTRS_DB_*` at a copy if in doubt.
 */
class ImportOtrsCertificates extends Command
{
    protected $signature = 'tims:import-otrs-certificates
                            {--connection=otrs : The database connection holding the OTRS tables}
                            {--dry-run : Count what would be imported without writing anything}';

    protected $description = 'Import certificates issued by OTRS so their QR codes keep verifying in TRAINS';

    public function handle(): int
    {
        $connection = DB::connection((string) $this->option('connection'));
        $schema = $connection->getSchemaBuilder();

        $rows = collect();

        if ($schema->hasTable('otrs_ccs_certificates')) {
            $rows = $rows->concat($this->fromRepository($connection));
        }

        if ($schema->hasTable('otrs_certificates')) {
            $known = $rows->pluck('certificate_number')->flip();
            $rows = $rows->concat(
                $this->fromCertificates($connection, $schema->hasColumn('otrs_certificates', 'verification_token'))
                    ->reject(fn (array $row) => $known->has($row['certificate_number']))
            );
        }

        if ($rows->isEmpty()) {
            $this->warn('No OTRS certificate tables were found on that connection, or they are empty.');

            return self::SUCCESS;
        }

        // OTRS's Certificates of Appearance carry no number and no QR code:
        // there is nothing to verify, and without a number they would all
        // overwrite one another in a single row.
        [$rows, $unnumbered] = $rows->partition(fn (array $row) => $row['certificate_number'] !== '');

        if ($unnumbered->isNotEmpty()) {
            $this->line("{$unnumbered->count()} unnumbered certificate(s) (Appearance) left out: they have no QR code to verify.");
        }

        $revoked = $rows->where('status', 'revoked')->count();

        if ($this->option('dry-run')) {
            $this->info("{$rows->count()} certificate(s) would be imported ({$revoked} revoked).");

            return self::SUCCESS;
        }

        $created = 0;

        foreach ($rows as $row) {
            $certificate = LegacyCertificate::updateOrCreate(
                ['certificate_number' => $row['certificate_number']],
                $row,
            );

            $created += $certificate->wasRecentlyCreated ? 1 : 0;
        }

        $this->info(sprintf(
            '%d certificate(s) imported: %d new, %d updated, %d revoked.',
            $rows->count(),
            $created,
            $rows->count() - $created,
            $revoked,
        ));

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function fromRepository(Connection $connection)
    {
        return $connection->table('otrs_ccs_certificates')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row) => $this->normalise([
                'certificate_number' => $row->certificate_number,
                'verification_token' => $row->verification_token ?? null,
                'qr_code_data' => $row->qr_code_data ?? null,
                'category' => $row->category ?? null,
                'participant_name' => $row->participant_name ?? '',
                'training_title' => $row->training_title ?? '',
                'venue' => $row->venue ?? null,
                'start_date' => $row->start_date ?? null,
                'end_date' => $row->end_date ?? null,
                'hours' => $row->no_hrs ?? null,
                'status' => $row->status ?? 'active',
                'issued_at' => $row->issued_at ?? null,
            ]));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function fromCertificates(Connection $connection, bool $hasToken)
    {
        return $connection->table('otrs_certificates as c')
            ->leftJoin('otrs_participants as p', 'p.id', '=', 'c.participant_id')
            ->leftJoin('otrs_trainings as t', 't.id', '=', 'c.training_id')
            ->orderBy('c.id')
            ->select([
                'c.certificate_number', 'c.cert_type', 'c.qr_code_data', 'c.status', 'c.issued_at',
                'p.fname', 'p.mname', 'p.lname', 'p.suffix',
                't.name as training_name', 't.location', 't.start_date', 't.end_date', 't.no_hrs',
                ...($hasToken ? ['c.verification_token'] : []),
            ])
            ->get()
            ->map(fn (object $row) => $this->normalise([
                'certificate_number' => $row->certificate_number,
                'verification_token' => $row->verification_token ?? null,
                'qr_code_data' => $row->qr_code_data ?? null,
                'category' => $row->cert_type ?? null,
                // OTRS's own display convention: first, middle initial, last.
                'participant_name' => trim(implode(' ', array_filter([
                    $row->fname ?? null,
                    filled($row->mname ?? null) ? mb_substr(trim($row->mname), 0, 1).'.' : null,
                    $row->lname ?? null,
                    $row->suffix ?? null,
                ]))),
                'training_title' => $row->training_name ?? '',
                'venue' => $row->location ?? null,
                'start_date' => $row->start_date ?? null,
                'end_date' => $row->end_date ?? null,
                'hours' => $row->no_hrs ?? null,
                'status' => $row->status ?? 'active',
                'issued_at' => $row->issued_at ?? null,
            ]));
    }

    /**
     * One OTRS row, as a legacy_certificates row.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalise(array $row): array
    {
        $token = filled($row['verification_token']) ? (string) $row['verification_token'] : null;

        $query = null;
        if (filled($row['qr_code_data'])) {
            parse_str((string) parse_url((string) $row['qr_code_data'], PHP_URL_QUERY), $parsed);
            $query = LegacyCertificate::normaliseQuery($parsed);
        }

        return [
            'source' => 'otrs',
            'certificate_number' => (string) $row['certificate_number'],
            'verification_token' => $token,
            'legacy_query' => $query,
            'category' => filled($row['category']) ? mb_strtolower((string) $row['category']) : null,
            'participant_name' => (string) $row['participant_name'] ?: 'Name not recorded',
            'training_title' => (string) $row['training_title'] ?: 'Title not recorded',
            'venue' => filled($row['venue']) ? (string) $row['venue'] : null,
            'start_date' => $this->date($row['start_date']),
            'end_date' => $this->date($row['end_date']),
            'hours' => filled($row['hours']) && (int) $row['hours'] > 0 ? (int) $row['hours'] : null,
            'status' => in_array(mb_strtolower((string) $row['status']), ['revoked', 'voided'], true) ? 'revoked' : 'valid',
            'issued_at' => $this->date($row['issued_at'], withTime: true),
        ];
    }

    /** OTRS stored zero dates rather than nulls in places. */
    private function date(mixed $value, bool $withTime = false): ?string
    {
        if (blank($value) || str_starts_with((string) $value, '0000-00-00')) {
            return null;
        }

        $date = CarbonImmutable::parse((string) $value);

        return $withTime ? $date->toDateTimeString() : $date->toDateString();
    }
}
