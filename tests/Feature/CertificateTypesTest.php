<?php

namespace Tests\Feature;

use App\Enums\CertificateType;
use App\Enums\Role;
use App\Enums\TrainingMode;
use App\Jobs\RenderCertificate;
use App\Models\ActivityLog;
use App\Models\Certificate;
use App\Models\CertificateBatch;
use App\Models\FieldOffice;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Notifications\CertificateReleased;
use App\Support\CertificateService;
use App\Support\CertificateSignatory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

/** The certificate formats, name lists and e-signatures carried over from OTRS. */
class CertificateTypesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(CertificateService::DISK);
        Cache::store('array')->clear();
        config([
            'office.default_signatory_name' => 'ATTY. ANA B. CRUZ', 'office.default_signatory_title' => 'Director IV',
            'office.hrd_signatory_name' => 'BEN D. REYES', 'office.hrd_signatory_title' => 'Chief HRS',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => Role::Admin, 'profile_completed_at' => now()]);
    }

    private function completed(array $training = [], ?int $officeId = null): Registration
    {
        $user = User::factory()->create(['profile_completed_at' => now()]);
        Profile::factory()->for($user)->create($officeId === null ? [] : ['field_office_id' => $officeId]);

        return Registration::factory()->completed()->create([
            'user_id' => $user->getKey(),
            'training_id' => Training::factory()->create(['mode' => TrainingMode::FaceToFace, ...$training])->getKey(),
        ]);
    }

    /** @param  array<string, mixed>|null  $data  null when IMIS is down */
    private function imisAnswers(?array $data): void
    {
        config(['services.imis.directory_url' => 'https://imis.test/employees', 'services.imis.directory_token' => 'token']);
        Http::fake(['imis.test/employees/signatories' => $data === null ? Http::response([], 500) : Http::response(['data' => $data])]);
    }

    private function officeHead(string $first, string $last, bool $signed = true): array
    {
        // A one-pixel PNG.
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        return ['id' => 1, 'fname' => $first, 'lname' => $last, 'signature' => $signed ? $png : null];
    }

    /** @return array<string, mixed> */
    private function batchInput(array $overrides = []): array
    {
        return [
            'type' => 'certification', 'title' => 'Agency Orientation', 'venue' => 'Tacloban City', 'mode' => 'face_to_face',
            'starts_at' => '2026-03-02', 'ends_at' => '2026-03-03', 'training_hours' => 16,
            'names' => "Juan Dela Cruz | Clerk II | Municipality of Palo\n\nMaria Santos\tNurse I\tProvincial Hospital\nPedro Penduko",
            ...$overrides,
        ];
    }

    #[DataProvider('formats')]
    public function test_each_format_is_issued_as_a_pdf(CertificateType $type, bool $numbered): void
    {
        $registration = $this->completed(['training_hours' => 24]);

        $this->actingAs($this->admin())
            ->post(route('admin.certificates.release', $registration), ['type' => $type->value])
            ->assertSessionHasNoErrors();

        $certificate = $registration->certificates()->sole();
        $this->assertSame($type, $certificate->type);
        $this->assertSame($numbered, $certificate->certificate_number !== null);
        $pdf = (string) Storage::disk(CertificateService::DISK)->get($certificate->file_path);
        $this->assertStringStartsWith('%PDF', $pdf);
        // Whole embedded fonts took these to 450 KB and more.
        $this->assertLessThan(150 * 1024, strlen($pdf));
    }

    public static function formats(): array
    {
        return [
            'completion' => [CertificateType::Completion, true],
            'certification' => [CertificateType::Certification, true],
            'appearance' => [CertificateType::Appearance, false],
            'merged' => [CertificateType::Merged, true],
            'merged certification' => [CertificateType::MergedCertification, true],
        ];
    }

    public function test_a_merged_certificate_is_for_face_to_face_trainings_only(): void
    {
        $registration = $this->completed(['mode' => TrainingMode::Hybrid]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.certificates.release', $registration), ['type' => 'merged'])
            ->assertSessionHasErrors('certificate');
        $this->actingAs($admin)->post(route('admin.certificates.release-training', $registration->training), ['type' => 'merged'])
            ->assertSessionHasErrors('certificate');
        $this->actingAs($admin)->post(route('admin.certificates.batches.store'), $this->batchInput(['type' => 'merged', 'mode' => 'online']))
            ->assertSessionHasErrors('type');

        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_an_appearance_does_not_wait_for_the_fee_and_is_not_the_certificate(): void
    {
        $registration = $this->completed(['payment_required' => true, 'payment_amount' => 1500]);
        $admin = $this->admin();

        $this->assertSame(['appearance'], CertificateService::issuableTypes($registration, $registration->training));

        $appearance = CertificateService::release($registration, $admin, CertificateType::Appearance);

        $this->assertNull($registration->refresh()->certificate, 'An Appearance must not read as the certificate of the training.');
        $this->get(route('certificates.verify', $appearance->verification_code))->assertNotFound();
        $this->expectException(ValidationException::class);
        CertificateService::release($registration, $admin, CertificateType::Certification);
    }

    public function test_each_format_is_issued_once(): void
    {
        $registration = $this->completed();
        $admin = $this->admin();

        $first = CertificateService::release($registration, $admin, CertificateType::Appearance);
        $again = CertificateService::release($registration, $admin, CertificateType::Appearance);
        CertificateService::release($registration, $admin);

        $this->assertTrue($first->is($again));
        $this->assertSame(2, $registration->certificates()->count());
    }

    public function test_a_bulk_release_issues_the_chosen_format(): void
    {
        $registration = $this->completed();

        $this->actingAs($this->admin())
            ->post(route('admin.certificates.release-training', $registration->training), ['type' => 'appearance'])
            ->assertSessionHasNoErrors();

        $this->assertSame(CertificateType::Appearance, $registration->certificates()->sole()->type);
    }

    public function test_an_online_certificate_carries_the_signature_saved_in_imis(): void
    {
        $this->imisAnswers(['director' => $this->officeHead('Ana Maria', 'Cruz'), 'hrd_chief' => $this->officeHead('Ben', 'Reyes')]);

        $online = Training::factory()->create(['mode' => TrainingMode::Online, 'signatory_name' => null]);
        $venue = Training::factory()->create(['mode' => TrainingMode::FaceToFace, 'signatory_name' => null]);

        $this->assertNotNull(CertificateSignatory::for($online, CertificateType::Completion)['signature']);
        $this->assertNotNull(CertificateSignatory::for($online, CertificateType::Appearance)['signature']);
        $this->assertNull(CertificateSignatory::for($venue, CertificateType::Completion)['signature']);
        Http::assertSentCount(1);
    }

    /** @param  array<string, mixed>|null  $director */
    #[DataProvider('missingSignatures')]
    public function test_an_online_release_is_refused_without_the_right_signature(?array $director, bool $imisUp, string $message): void
    {
        $director = $director === null ? null : $this->officeHead(...$director);
        $this->imisAnswers($imisUp ? ['director' => $director, 'hrd_chief' => null] : null);
        $registration = $this->completed(['mode' => TrainingMode::Online, 'signatory_name' => null]);
        $admin = $this->admin();

        foreach ([route('admin.certificates.release', $registration), route('admin.certificates.release-training', $registration->training)] as $url) {
            $this->actingAs($admin)->post($url)->assertSessionHasErrors('certificate');
            $this->assertStringContainsString($message, session('errors')->first('certificate'));
        }

        $this->assertDatabaseCount('certificates', 0);
    }

    public static function missingSignatures(): array
    {
        return [
            'IMIS is down' => [null, false, 'IMIS does not say'],
            'never saved' => [['Ana', 'Cruz', false], true, 'no e-signature saved'],
            'somebody else heads the office' => [['Ana', 'Lopez'], true, 'IMIS lists Ana Lopez'],
        ];
    }

    public function test_a_guest_signatory_never_gets_the_directors_signature(): void
    {
        $this->imisAnswers(['director' => $this->officeHead('Ana', 'Cruz'), 'hrd_chief' => null]);
        $training = Training::factory()->create(['mode' => TrainingMode::Online, 'signatory_name' => 'GUEST SPEAKER']);

        $this->assertSame(
            ['name' => 'GUEST SPEAKER', 'title' => null, 'signature' => null],
            CertificateSignatory::for($training, CertificateType::Completion),
        );
    }

    public function test_a_list_of_names_becomes_verifiable_certificates(): void
    {
        $this->actingAs($this->admin())->post(route('admin.certificates.batches.store'), $this->batchInput())
            ->assertSessionHasNoErrors();

        $batch = CertificateBatch::sole();
        $certificates = $batch->certificates()->orderBy('id')->get();

        $this->assertSame(
            [['Juan Dela Cruz', 'Clerk II', 'Municipality of Palo'], ['Maria Santos', 'Nurse I', 'Provincial Hospital'], ['Pedro Penduko', null, null]],
            $certificates->map(fn (Certificate $c) => [$c->recipient_name, $c->recipient_position, $c->recipient_agency])->all(),
        );
        $this->assertCount(3, $certificates->pluck('certificate_number')->filter()->unique());
        $certificates->each(fn (Certificate $c) => Storage::disk(CertificateService::DISK)->assertExists($c->file_path));

        $this->get(route('certificates.verify', $certificates[0]->verification_code))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('certificate.participant', 'Juan Dela Cruz')
                ->where('certificate.training', 'Agency Orientation')
                ->where('certificate.duration_days', 2));

        foreach ([route('admin.certificates.index', ['batch' => $batch->id]), route('admin.certificates.show', $certificates[0]), route('admin.certificates.batches')] as $url) {
            $this->get($url)->assertOk();
        }
        $this->post(route('admin.certificates.resend', $certificates[0]))->assertNotFound();
        $this->post(route('admin.certificates.regenerate', $certificates[0]))->assertSessionHasNoErrors();
        $this->get(route('admin.certificates.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('stats.total', 3)->where('stats.not_emailed', 0));
    }

    public function test_a_list_that_cannot_be_read_issues_nothing(): void
    {
        $admin = $this->admin();
        $tooMany = implode("\n", array_map(fn (int $i) => "Person {$i}", range(1, 201)));

        foreach (["\n \n", ' | Clerk', $tooMany, str_repeat('a', 300)] as $names) {
            $this->actingAs($admin)->post(route('admin.certificates.batches.store'), $this->batchInput(['names' => $names]))
                ->assertSessionHasErrors('names');
        }

        $this->assertDatabaseCount('certificate_batches', 0);
        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_only_what_has_no_pdf_yet_is_prepared_again(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.certificates.batches.store'), $this->batchInput());
        $batch = CertificateBatch::sole();
        $batch->certificates()->oldest('id')->firstOrFail()->forceFill(['generated_at' => null, 'file_path' => null])->save();

        Queue::fake();
        $this->actingAs($admin)->post(route('admin.certificates.batches.retry', $batch))->assertSessionHas('success');

        Queue::assertPushed(RenderCertificate::class, 1);
    }

    public function test_name_lists_are_hrds_and_unseen_by_a_field_office(): void
    {
        $this->actingAs($this->admin())->post(route('admin.certificates.batches.store'), $this->batchInput());
        $certificate = Certificate::query()->oldest('id')->firstOrFail();

        $fieldOffice = User::factory()->create([
            'role' => Role::FieldOffice, 'field_office_id' => FieldOffice::factory()->create()->getKey(), 'profile_completed_at' => now(),
        ]);
        $this->flushSession();
        $this->actingAs($fieldOffice);

        $this->get(route('admin.certificates.batches'))->assertForbidden();
        $this->post(route('admin.certificates.batches.store'), $this->batchInput())->assertForbidden();
        $this->get(route('admin.certificates.show', $certificate))->assertNotFound();
        $this->get(route('admin.certificates.download', $certificate))->assertNotFound();
        $this->get(route('admin.certificates.index', ['batch' => $certificate->certificate_batch_id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('certificates.data', 0)->where('batchTitle', null));
    }

    public function test_the_zip_holds_the_viewers_own_valid_certificates(): void
    {
        $admin = $this->admin();
        [$mine, $theirs] = FieldOffice::factory()->count(2)->create()->all();
        $ours = CertificateService::release($this->completed(officeId: $mine->getKey()), $admin);
        $revoked = CertificateService::release($this->completed(officeId: $mine->getKey()), $admin);
        CertificateService::revoke($revoked, $admin, 'Issued by mistake');
        CertificateService::release($this->completed(officeId: $theirs->getKey()), $admin);

        $this->actingAs(User::factory()->create([
            'role' => Role::FieldOffice, 'field_office_id' => $mine->getKey(), 'profile_completed_at' => now(),
        ]));
        $response = $this->get(route('admin.certificates.zip'))->assertOk()->assertDownload('csc-trains-certificates.zip');

        $file = $response->baseResponse;

        if (! $file instanceof BinaryFileResponse) {
            $this->fail('The ZIP is not a file response.');
        }

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getFile()->getPathname()));
        $this->assertSame(1, $zip->count());
        $this->assertStringStartsWith($ours->certificate_number, (string) $zip->getNameIndex(0));
        $zip->close();
        $this->assertDatabaseHas('activity_logs', ['action' => 'export.downloaded']);
    }

    public function test_the_zip_can_hold_only_the_ticked_certificates(): void
    {
        $admin = $this->admin();
        $ticked = CertificateService::release($this->completed(), $admin);
        CertificateService::release($this->completed(), $admin);

        $file = $this->actingAs($admin)
            ->get(route('admin.certificates.zip', ['ids' => [$ticked->getKey()]]))
            ->assertOk()
            ->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $file);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getFile()->getPathname()));
        $this->assertSame(1, $zip->count());
        $this->assertStringStartsWith($ticked->certificate_number, (string) $zip->getNameIndex(0));
        $zip->close();
    }

    public function test_ticked_certificates_are_re_sent_or_regenerated_together(): void
    {
        Notification::fake();
        $admin = $this->admin();
        [$mine, $theirs] = FieldOffice::factory()->count(2)->create()->all();
        $first = CertificateService::release($this->completed(officeId: $mine->getKey()), $admin);
        $second = CertificateService::release($this->completed(officeId: $mine->getKey()), $admin);
        $revoked = CertificateService::release($this->completed(officeId: $mine->getKey()), $admin);
        CertificateService::revoke($revoked, $admin, 'Issued by mistake');
        $elsewhere = CertificateService::release($this->completed(officeId: $theirs->getKey()), $admin);
        Certificate::query()->update(['email_sent_at' => null]);
        Notification::fake();

        $ids = [$first->id, $second->id, $revoked->id, $elsewhere->id];
        $this->actingAs(User::factory()->create([
            'role' => Role::FieldOffice, 'field_office_id' => $mine->getKey(), 'profile_completed_at' => now(),
        ]));

        $this->post(route('admin.certificates.bulk'), ['action' => 'resend', 'ids' => $ids])
            ->assertSessionHas('success', fn (string $message) => str_starts_with($message, '2 certificates re-sent. 2 skipped'));
        Notification::assertSentTo([$first->user, $second->user], CertificateReleased::class);
        Notification::assertNotSentTo([$revoked->user, $elsewhere->user], CertificateReleased::class);
        $this->assertNull($elsewhere->fresh()->email_sent_at);

        $this->post(route('admin.certificates.bulk'), ['action' => 'regenerate', 'ids' => $ids])
            ->assertSessionHas('success', fn (string $message) => str_starts_with($message, '2 certificates regenerated. 2 skipped'));
        $this->assertDatabaseCount('activity_logs', ActivityLog::where('action', '!=', 'certificate.regenerated')->count() + 2);
    }

    public function test_a_bulk_regenerate_skips_your_own_and_says_why_it_stopped(): void
    {
        $admin = $this->admin();
        $registration = $this->completed();
        $certificate = CertificateService::release($registration, $admin);
        $registration->user->forceFill(['role' => Role::Admin])->save();

        $this->actingAs($registration->user->refresh())
            ->post(route('admin.certificates.bulk'), ['action' => 'regenerate', 'ids' => [$certificate->id]])
            ->assertSessionHasErrors('certificate');
        $this->assertDatabaseMissing('activity_logs', ['action' => 'certificate.regenerated']);

        // An online training needs an e-signature, and IMIS is down.
        $certificate->training->update(['mode' => TrainingMode::Online]);
        $this->imisAnswers(null);
        $this->flushSession();
        $this->actingAs($admin)
            ->post(route('admin.certificates.bulk'), ['action' => 'regenerate', 'ids' => [$certificate->id]])
            ->assertSessionHasErrors(['certificate' => "0 certificates regenerated. Stopped at {$certificate->reference()} ({$certificate->holderName()}): IMIS does not say who signs this certificate right now, so the e-signature could not be added. Nothing was issued."]);
    }

    public function test_management_may_not_use_the_bulk_actions(): void
    {
        $this->actingAs(User::factory()->create(['role' => Role::Management, 'profile_completed_at' => now()]))
            ->post(route('admin.certificates.bulk'), ['action' => 'resend', 'ids' => [1]])
            ->assertForbidden();
    }

    public function test_hours_are_spelled_out(): void
    {
        $this->assertSame(
            ['eight', 'twenty-four', 'forty', 'one hundred twenty'],
            array_map(CertificateService::inWords(...), [8, 24, 40, 120]),
        );
    }
}
