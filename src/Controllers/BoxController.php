<?php

declare(strict_types=1);

namespace DoseNest\Controllers;

use DoseNest\Services\BoxService;
use DoseNest\Support\Request;
use DoseNest\Support\Response;

final class BoxController extends BaseController
{
    public function __construct(private readonly BoxService $service)
    {
    }

    public function index(Request $request, array $params): Response
    {
        return Response::success($this->service->listBoxes(), 'Boxes retrieved successfully');
    }

    public function show(Request $request, array $params): Response
    {
        $id = $this->parseId((string) ($params['id'] ?? ''), 'box id');
        return Response::success($this->service->getBox($id), 'Box retrieved successfully');
    }
}
