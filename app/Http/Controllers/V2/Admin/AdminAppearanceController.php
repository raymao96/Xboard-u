<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminAppearanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAppearanceController extends Controller
{
    public function __construct(private readonly AdminAppearanceService $appearance)
    {
    }

    public function index(): JsonResponse
    {
        return $this->success($this->appearance->listing());
    }

    public function upload(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()
            || strtolower($file->getClientOriginalExtension()) !== 'json' || $file->getSize() > 16384) {
            return $this->fail([422, __('appearance.file')]);
        }
        $this->appearance->upload($file->get());
        return $this->success(true);
    }

    public function activate(Request $request): JsonResponse
    {
        $params = $request->validate(['id' => 'required|string']);
        return $this->success($this->appearance->activate($params['id']));
    }

    public function delete(Request $request): JsonResponse
    {
        $params = $request->validate(['id' => 'required|string']);
        $this->appearance->delete($params['id']);
        return $this->success(true);
    }
}
