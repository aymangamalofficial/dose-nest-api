<?php

declare(strict_types=1);

namespace DoseNest\Controllers;

use DoseNest\Services\ScheduleService;
use DoseNest\Support\Request;
use DoseNest\Support\Response;

final class ScheduleController extends BaseController
{
    public function __construct(private readonly ScheduleService $service)
    {
    }

    public function index(Request $request, array $params): Response
    {
        $assignmentId = $this->parseOptionalInt($request->queryParam('assignment_id'), 'assignment_id', 1);
        $activeOnly = $this->parseOptionalBool($request->queryParam('is_active'), 'is_active');

        return Response::success(
            ['schedules' => $this->service->listSchedules($assignmentId, $activeOnly)],
            'Schedules retrieved successfully'
        );
    }

    public function show(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'schedule id');
        return Response::success($this->service->getSchedule($id), 'Schedule retrieved successfully');
    }

    public function store(Request $request, array $params): Response
    {
        $created = $this->service->createSchedule($request->json());
        return Response::success($created, 'Schedule created successfully', 201);
    }

    public function update(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'schedule id');
        $updated = $this->service->updateSchedule($id, $request->json());
        return Response::success($updated, 'Schedule updated successfully');
    }

    public function destroy(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'schedule id');
        $this->service->deleteSchedule($id);
        return Response::success([], 'Schedule deleted successfully');
    }
}
