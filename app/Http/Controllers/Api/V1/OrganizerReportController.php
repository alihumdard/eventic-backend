<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organizer;
use App\Services\OrganizerReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Screen 31: reports and analytics, with CSV and PDF exports (section 6, Reporting). */
class OrganizerReportController extends Controller
{
    /** GET /organizer/reports?from=&to=&event= */
    public function index(Request $request): JsonResponse
    {
        $organizer = $this->organizer($request);
        $report = $this->report($request, $organizer);

        return response()->json($report->data() + [
            'filters' => [
                'events' => $organizer->events()->orderByDesc('starts_at')->get()->map(fn ($e) => ['id' => $e->id, 'title' => $e->title()])->values(),
            ],
        ]);
    }

    /** GET /organizer/reports/export?format=csv|pdf&from=&to=&event= */
    public function export(Request $request): StreamedResponse|Response
    {
        $organizer = $this->organizer($request);
        $report = $this->report($request, $organizer);
        $data = $report->data();
        $name = 'eventic-'.__('reports.file').'-'.$data['period']['from'].'-'.$data['period']['to'];

        if ($request->query('format') === 'pdf') {
            $pdf = Pdf::loadView('pdf.report', [
                'data' => $data,
                'organizer' => $organizer,
                'eventTitle' => $report->eventId ? collect($data['events'])->first()['title'] ?? null : null,
                'fmt' => fn (int $n) => $this->money($n),
                'day' => fn (string $d) => $this->day($d),
            ])->setPaper('a4')->setOption(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true]);

            return response($pdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"',
            ]);
        }

        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $s = $data['stats'];
            fputcsv($out, [__('reports.period'), $data['period']['from'], $data['period']['to']], ';');
            foreach (['orders', 'tickets', 'checked_in', 'revenue', 'commission', 'net'] as $k) {
                fputcsv($out, [__("reports.stats.$k"), $s[$k]], ';');
            }
            fputcsv($out, [], ';');
            fputcsv($out, [__('reports.cols.event'), __('reports.cols.date'), __('reports.stats.orders'), __('reports.stats.tickets'), __('reports.cols.capacity'), __('reports.stats.revenue'), __('reports.stats.net'), __('reports.stats.checked_in'), __('reports.cols.attendance')], ';');
            foreach ($data['events'] as $e) {
                fputcsv($out, [
                    $e['title'],
                    $e['starts_at'] ? CarbonImmutable::parse($e['starts_at'])->setTimezone(OrganizerReport::TZ)->format('Y-m-d H:i') : '',
                    $e['orders'], $e['tickets'], $e['capacity'], $e['revenue'], $e['net'], $e['checked_in'],
                    $e['attendance'] === null ? '' : $e['attendance'],
                ], ';');
            }
            fputcsv($out, [], ';');
            fputcsv($out, [__('reports.cols.date'), __('reports.stats.orders'), __('reports.stats.tickets'), __('reports.stats.revenue'), __('reports.stats.net')], ';');
            foreach ($data['series'] as $row) {
                fputcsv($out, [$row['date'], $row['orders'], $row['tickets'], $row['revenue'], $row['net']], ';');
            }
            fclose($out);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ---------------------------------------------------------------------

    private function report(Request $request, Organizer $organizer): OrganizerReport
    {
        $event = $request->integer('event') ?: null;
        if ($event) {
            abort_unless($organizer->events()->whereKey($event)->exists(), 404);
        }

        return new OrganizerReport($organizer, $request->query('from'), $request->query('to'), $event);
    }

    private function money(int $n): string
    {
        return (app()->getLocale() === 'en' ? number_format($n) : number_format($n, 0, ',', ' ')).' FCFA';
    }

    private function day(string $d): string
    {
        $date = CarbonImmutable::parse(strlen($d) === 7 ? $d.'-01' : $d)->locale(app()->getLocale());

        return strlen($d) === 7 ? $date->isoFormat('MMMM YYYY') : $date->isoFormat('D MMM YYYY');
    }

    private function organizer(Request $request): Organizer
    {
        $organizer = $request->user()->organizer;
        abort_if(! $organizer, 403, __('messages.no_organizer_profile'));

        return $organizer;
    }
}
