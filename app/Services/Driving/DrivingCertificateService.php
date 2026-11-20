<?php

namespace App\Services\Driving;

use App\Models\Driving\DrivingStudent;
use App\Models\Organization;
use App\Services\Background\ReportBrandingService;
use Dompdf\Dompdf;
use Dompdf\Options;

class DrivingCertificateService
{
    public function __construct(protected ReportBrandingService $branding) {}

    /**
     * @return array{binary: string, filename: string}
     */
    public function buildForStudent(DrivingStudent $student, Organization $organization): array
    {
        $student->loadMissing([
            'enrolments.course',
            'enrolments.package',
            'assessments',
            'lessons.instructor',
        ]);

        $enrolment = $student->enrolments
            ->sortByDesc(fn ($row) => $row->enrolled_on?->timestamp ?? 0)
            ->first();

        abort_unless($this->isComplete($student, $enrolment), 422, 'Complete the course before issuing a certificate.');

        $branding = $this->branding->forOrganization($organization);
        $settings = is_array($organization->module_settings)
            ? ($organization->module_settings['driving'] ?? [])
            : [];
        $schoolName = trim((string) ($settings['school_name'] ?? '')) ?: (string) ($organization->org_name ?? '');

        $passedKinds = $student->assessments
            ->filter(fn ($row) => (bool) $row->passed)
            ->pluck('kind')
            ->all();

        $instructorName = $student->lessons
            ->sortByDesc('starts_at')
            ->first()?->instructor?->full_name ?? '';

        $issuedOn = now();
        $certificateNumber = sprintf(
            'CERT-%s-%s',
            preg_replace('/[^A-Za-z0-9-]+/', '', (string) $student->student_number) ?: $student->id,
            $issuedOn->format('Ymd'),
        );

        $html = $this->buildHtml([
            'schoolName' => $schoolName,
            'logoDataUri' => $branding['logo_data_uri'] ?? null,
            'primaryColor' => $this->primaryColor($organization),
            'student' => $student,
            'courseName' => $enrolment?->course?->name ?: 'Driving Course',
            'licenceCategory' => $enrolment?->course?->licence_category ?: '',
            'packageName' => $enrolment?->package?->name ?: '',
            'lessonsCompleted' => (int) ($enrolment?->lessons_completed ?? 0),
            'lessonsRequired' => (int) ($enrolment?->lessons_required ?? 0),
            'theoryPassed' => in_array('theory', $passedKinds, true),
            'practicalPassed' => in_array('practical', $passedKinds, true),
            'instructorName' => $instructorName,
            'issuedOn' => $issuedOn,
            'certificateNumber' => $certificateNumber,
            'footer' => (string) ($branding['document_footer_text'] ?? ''),
        ]);

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $student->student_number) ?: ('student-'.$student->id);

        return [
            'binary' => $dompdf->output(),
            'filename' => 'certificate-'.$safe.'.pdf',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function buildHtml(array $data): string
    {
        $primary = $this->esc((string) $data['primaryColor']);
        $school = $this->esc((string) $data['schoolName']);
        $name = $this->esc((string) $data['student']->full_name);
        $studentNumber = $this->esc((string) $data['student']->student_number);
        $course = $this->esc((string) $data['courseName']);
        $licence = trim((string) $data['licenceCategory']);
        $package = trim((string) $data['packageName']);
        $instructor = $this->esc((string) ($data['instructorName'] ?: ' ____________________ '));
        $issuedOn = $this->esc($data['issuedOn']->format('j F Y'));
        $certificateNumber = $this->esc((string) $data['certificateNumber']);
        $footer = $this->esc((string) $data['footer']);
        $logo = is_string($data['logoDataUri'] ?? null) && $data['logoDataUri'] !== ''
            ? '<img src="'.$this->esc((string) $data['logoDataUri']).'" style="height:54px;max-width:160px" alt="">'
            : '';

        $courseLine = $course;
        if ($licence !== '' && stripos((string) $data['courseName'], $licence) === false) {
            $courseLine .= ' ('.$this->esc($licence).')';
        }
        $packageLine = $package !== '' ? '<p class="muted">'.$this->esc($package).'</p>' : '';
        $lessonsLine = (int) $data['lessonsRequired'] > 0
            ? (int) $data['lessonsCompleted'].' of '.(int) $data['lessonsRequired'].' lessons completed'
            : (int) $data['lessonsCompleted'].' lessons completed';
        $theory = $data['theoryPassed'] ? 'Passed' : 'Pending';
        $practical = $data['practicalPassed'] ? 'Passed' : 'Pending';
        $footerLine = $footer !== '' ? '<p class="footer-text">'.$footer.'</p>' : '';

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 0; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: 'DejaVu Sans', sans-serif; color: #0f172a; }
  .sheet { padding: 26px; }
  .frame { border: 3px solid {$primary}; border-radius: 10px; padding: 8px; height: 100%; }
  .inner { border: 1px solid {$primary}; border-radius: 6px; padding: 30px 46px 24px; text-align: center; }
  .header { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
  .header td { vertical-align: middle; }
  .school { font-size: 17px; font-weight: bold; letter-spacing: 2px; }
  .school-sub { font-size: 10px; letter-spacing: 3px; color: #64748b; text-transform: uppercase; }
  .title { color: {$primary}; font-size: 34px; font-weight: bold; letter-spacing: 6px; margin: 26px 0 4px; }
  .subtitle { font-size: 11px; letter-spacing: 4px; color: #64748b; text-transform: uppercase; margin-bottom: 22px; }
  .intro { font-size: 12px; color: #475569; margin: 0; }
  .name { font-family: 'DejaVu Serif', serif; font-size: 30px; font-weight: bold; margin: 10px 0 2px; border-bottom: 1px solid #cbd5e1; display: inline-block; padding: 0 34px 6px; }
  .student-number { font-size: 10px; color: #64748b; letter-spacing: 2px; margin-top: 4px; }
  .body { font-size: 13px; line-height: 1.55; color: #334155; margin: 18px auto 0; max-width: 640px; }
  .course { font-weight: bold; color: #0f172a; }
  .muted { font-size: 11px; color: #64748b; margin: 2px 0 0; }
  table.facts { margin: 22px auto 0; border-collapse: collapse; }
  table.facts td { border: 1px solid #e2e8f0; padding: 8px 22px; font-size: 11px; color: #334155; }
  table.facts .label { color: #64748b; letter-spacing: 1px; text-transform: uppercase; font-size: 9px; }
  .signatures { width: 100%; border-collapse: collapse; margin-top: 40px; }
  .signatures td { width: 50%; text-align: center; font-size: 11px; color: #475569; padding: 0 40px; }
  .sig-line { border-top: 1px solid #94a3b8; margin-bottom: 5px; height: 26px; }
  .meta { margin-top: 26px; font-size: 9px; color: #94a3b8; letter-spacing: 1px; }
  .footer-text { margin: 6px 0 0; font-size: 9px; color: #94a3b8; }
</style>
</head>
<body>
<div class="sheet">
  <div class="frame">
    <div class="inner">
      <table class="header">
        <tr>
          <td style="width:30%;text-align:left">{$logo}</td>
          <td>
            <div class="school">{$school}</div>
            <div class="school-sub">Driving School</div>
          </td>
          <td style="width:30%"></td>
        </tr>
      </table>

      <div class="title">CERTIFICATE</div>
      <div class="subtitle">Of Course Completion</div>

      <p class="intro">This is to certify that</p>
      <div class="name">{$name}</div>
      <div class="student-number">{$studentNumber}</div>

      <div class="body">
        has successfully completed the <span class="course">{$courseLine}</span> course
        {$packageLine}
        including all required theory and practical training.
      </div>

      <table class="facts">
        <tr>
          <td><div class="label">Lessons</div>{$lessonsLine}</td>
          <td><div class="label">Theory</div>{$theory}</td>
          <td><div class="label">Practical</div>{$practical}</td>
          <td><div class="label">Issued</div>{$issuedOn}</td>
        </tr>
      </table>

      <table class="signatures">
        <tr>
          <td><div class="sig-line"></div>{$instructor}<div class="label">Instructor</div></td>
          <td><div class="sig-line"></div>School Director<div class="label">Authorised signatory</div></td>
        </tr>
      </table>

      <div class="meta">Certificate No. {$certificateNumber}</div>
      {$footerLine}
    </div>
  </div>
</div>
</body>
</html>
HTML;
    }

    protected function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function isComplete(DrivingStudent $student, $enrolment = null): bool
    {
        if ($student->status === 'completed') {
            return true;
        }

        if ($enrolment === null) {
            $enrolment = $student->enrolments->sortByDesc(fn ($row) => $row->enrolled_on?->timestamp ?? 0)->first();
        }

        if ($enrolment === null) {
            return false;
        }

        if ($enrolment->status === 'completed' || $enrolment->status === 'graduated') {
            return true;
        }

        return (int) $enrolment->lessons_required > 0
            && (int) $enrolment->lessons_completed >= (int) $enrolment->lessons_required;
    }

    protected function primaryColor(Organization $organization): string
    {
        $color = trim((string) ($organization->primary_color ?? ''));

        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1 ? $color : '#185FA5';
    }
}
