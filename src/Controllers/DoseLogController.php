<?php

declare(strict_types=1);

namespace DoseNest\Controllers;

use DoseNest\Services\DoseLogService;
use DoseNest\Support\Request;
use DoseNest\Support\Response;

final class DoseLogController extends BaseController
{
    public function __construct(private readonly DoseLogService $service)
    {
    }

    public function index(Request $request, array $params): Response
    {
        $result = $this->service->listDoseLogs([
            'date' => $request->queryParam('date'),
            'status' => $request->queryParam('status'),
            'box_id' => $request->queryParam('box_id'),
            'medication_id' => $request->queryParam('medication_id'),
            'page' => $request->queryParam('page'),
            'per_page' => $request->queryParam('per_page'),
        ]);

        return Response::success($result, 'Dose logs retrieved successfully');
    }

    public function show(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'dose log id');
        return Response::success($this->service->getDoseLog($id), 'Dose log retrieved successfully');
    }

    public function confirm(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'dose log id');
        $updated = $this->service->confirmIntake($id, $request->json());
        return Response::success($updated, 'Medication intake confirmed successfully');
    }
}
