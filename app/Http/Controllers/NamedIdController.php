<?php

namespace App\Http\Controllers;

use App\Models\Story;
use App\Services\NamedIds;
use Illuminate\Http\Request;

class NamedIdController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate(['text' => 'nullable|string|max:1000', 'story_id' => 'nullable|integer']);
        $story = isset($data['story_id']) ? Story::where('user_id', $request->user()->id)->findOrFail($data['story_id']) : null;

        return response()->json(['id' => NamedIds::next($data['text'] ?? null, $story)]);
    }
}
