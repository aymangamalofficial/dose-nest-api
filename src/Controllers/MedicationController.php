<?php

declare(strict_types=1);

namespace DoseNest\Controllers;

use DoseNest\Services\MedicationService;
use DoseNest\Support\Request;
use DoseNest\Support\Response;

final class MedicationController extends BaseController
{
    public function __construct(private readonly MedicationService $service)
    {
    }

    public function index(Request $request, array $params): Response
    {
        return Response::success(
            ['medications' => $this->service->listMedications()],
            'Medications retrieved successfully'
        );
    }

    public function show(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'medication id');
        return Response::success($this->service->getMedication($id), 'Medication retrieved successfully');
    }

    public function store(Request $request, array $params): Response
    {
        $created = $this->service->createMedication($request->json());
        return Response::success($created, 'Medication created successfully', 201);
    }

    public function update(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'medication id');
        $updated = $this->service->updateMedication($id, $request->json());
        return Response::success($updated, 'Medication updated successfully');
    }

    public function destroy(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'medication id');
        $this->service->deleteMedication($id);
        return Response::success([], 'Medication deleted successfully');
    }
}
