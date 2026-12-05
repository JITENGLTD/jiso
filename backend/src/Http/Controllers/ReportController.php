<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Request;
use App\Domain\Admin\ReportService;

/**
 * The user facing reporting API.
 *
 * A user reports something, follows the outcome of their own reports and
 * appeals a decision the moderation team made about them.
 */
final class ReportController extends Controller
{
    /**
     * GET /api/v1/report-categories
     */
    public function categories(Request $request): array
    {
        return ['categories' => ReportService::categories(true)];
    }

    /**
     * POST /api/v1/reports
     */
    public function create(Request $request): array
    {
        $data = $this->validate($request, [
            'target_type' => 'required|string|in:' . implode(',', ReportService::TARGET_TYPES),
            'target_id' => 'required|int',
            'category' => 'required|string|max:64',
            'note' => 'nullable|string|max:2000',
            'evidence_media_ids' => 'nullable|array',
            'block' => 'nullable|bool',
        ]);

        return ReportService::create($this->userId(), $data);
    }

    /**
     * GET /api/v1/reports/mine
     */
    public function mine(Request $request): array
    {
        $page = $this->pagination($request, 25, 100);
        $result = ReportService::myReports($this->userId(), $page['limit'], $page['offset']);

        return $this->collection($result['items'], $result['total'], $page['limit'], $page['offset']);
    }

    /**
     * POST /api/v1/appeals
     */
    public function createAppeal(Request $request): array
    {
        $data = $this->validate($request, [
            'subject' => 'required|string|max:200',
            'body' => 'required|string|max:4000',
            'report_id' => 'nullable|int',
        ]);

        return ReportService::createAppeal($this->userId(), $data);
    }
}
