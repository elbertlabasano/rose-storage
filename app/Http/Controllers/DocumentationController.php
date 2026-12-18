<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

class DocumentationController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['html' => view('storage-api')->render()])
            ->header('Cache-Control', 'private, no-store');
    }
}
