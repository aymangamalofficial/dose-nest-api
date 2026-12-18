<?php

declare(strict_types=1);

namespace DoseNest\Controllers;

use DoseNest\Services\AssignmentService;
use DoseNest\Support\Request;
use DoseNest\Support\Response;

final class AssignmentController extends BaseController
{
    public function __construct(private readonly AssignmentService $service)
    {
    }

    public function index(Request $request, array $params): Response
    {
        $boxId = $this->parseOptionalInt($request->queryParam('box_id'), 'box_id', 1, 3);
        $medicationId = $this->parseOptionalInt($request->queryParam('medication_id'), 'medication_id', 1);
        $activeOnly = $this->parseOptionalBool($request->queryParam('is_active'), 'is_active');

        return Response::success(
            ['assignments' => $this->service->listAssignments($boxId, $medicationId, $activeOnly)],
            'Assignments retrieved successfully'
        );
    }

    public function show(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'assignment id');
        return Response::success($this->service->getAssignment($id), 'Assignment retrieved successfully');
    }

    public function store(Request $request, array $params): Response
    {
        $created = $this->service->createAssignment($request->json());
        return Response::success($created, 'Assignment created successfully', 201);
    }

    public function update(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'assignment id');
        $updated = $this->service->updateAssignment($id, $request->json());
        return Response::success($updated, 'Assignment updated successfully');
    }

    public function destroy(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'assignment id');
        $this->service->deleteAssignment($id);
        return Response::success([], 'Assignment deleted successfully');
    }
}
