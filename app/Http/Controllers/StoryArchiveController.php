<?php

namespace App\Http\Controllers;

use App\Models\Story;
use App\Services\StoryArchive;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StoryArchiveController extends Controller
{
    public function export(Request $request, Story $story, StoryArchive $archives)
    {
        abort_unless($story->user_id === $request->user()->id, 404);
        $path = $archives->export($story);

        return response()->download($path, (Str::slug($story->title) ?: 'story').'.vsg.zip', [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend(true);
    }

    public function import(Request $request, StoryArchive $archives)
    {
        $request->validate(['archive' => 'required|file|max:'.config('archive.max_upload_kb')]);
        $story = $archives->import($request->file('archive')->getRealPath(), $request->user());

        return redirect()->route('dashboard')->with('status', 'Imported "'.$story->title.'" as a new story. Historical API usage was not charged.');
    }
}
