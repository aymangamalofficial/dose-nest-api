<?php

declare(strict_types=1);

namespace DoseNest\Controllers;

use DoseNest\Services\DeviceService;
use DoseNest\Support\Request;
use DoseNest\Support\Response;

final class DeviceController extends BaseController
{
    public function __construct(private readonly DeviceService $service)
    {
    }

    public function nextCommand(Request $request, array $params): Response
    {
        $result = $this->service->getNextCommand();
        $message = isset($result['command_id'])
            ? 'Pending command retrieved'
            : 'No pending commands available';

        return Response::success($result, $message);
    }

    public function completeCommand(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'command id');
        $result = $this->service->completeCommand($id, $request->json());

        return Response::success($result, 'Command execution status recorded');
    }

    public function heartbeat(Request $request, array $params): Response
    {
        $result = $this->service->heartbeat($request->json());
        return Response::success($result, 'Heartbeat recorded successfully');
    }

    public function boxesStatus(Request $request, array $params): Response
    {
        $result = $this->service->reportBoxesStatus($request->json());
        return Response::success($result, 'Box statuses updated successfully');
    }
}
