<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Services\MonthlyUssdReportService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function monthly(Request $request, MonthlyUssdReportService $reports): View
    {
        $client = $request->user();
        $period = $reports->resolvePeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        $summary = $reports->buildSummary($client, $period['start'], $period['end'], false);
        $months = $reports->availableMonths($client->id);

        return view('client.reports-monthly', [
            'client' => $client,
            'period' => $period,
            'summary' => $summary,
            'months' => $months,
        ]);
    }

    public function downloadMonthly(Request $request, MonthlyUssdReportService $reports): BinaryFileResponse
    {
        $client = $request->user();
        $period = $reports->resolvePeriod(
            $request->query('month'),
            $request->query('date_from'),
            $request->query('date_to')
        );

        return $reports->streamXlsxDownload(
            $client,
            $period['start'],
            $period['end'],
            $period['label'],
            $period['short_label']
        );
    }
}
