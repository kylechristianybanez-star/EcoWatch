<?php

namespace App\Http\Controllers\Cgso;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use Illuminate\Http\Request;

/** Manages CGSO public announcements. */
class AnnouncementController extends Controller
{
    public function index()
    {
        $announcements = Announcement::orderByDesc('published_on')
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();

        return view('cgso.announcements', ['announcements' => $announcements]);
    }

    // Shared rules for creating and editing announcements.
    private function rules(): array
    {
        return [
            'category' => 'required|in:'.implode(',', Announcement::CATEGORIES),
            'title' => 'required|string|max:150',
            'body' => 'required|string|max:1500',
        ];
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        // Avoid duplicate announcement titles on the same day.
        $alreadyPostedToday = Announcement::where('title', $data['title'])
            ->where('published_on', now()->toDateString())
            ->exists();
        if ($alreadyPostedToday) {
            return back()->with('success', 'That announcement was already posted today.');
        }

        $data['published_on'] = now()->toDateString();
        Announcement::create($data);

        return back()->with('success', 'Announcement posted.');
    }

    public function update(Request $request, Announcement $announcement)
    {
        $data = $request->validate($this->rules());
        $announcement->update($data);

        return back()->with('success', 'Announcement updated.');
    }

    public function destroy(Announcement $announcement)
    {
        $announcement->delete();

        return back()->with('success', 'Announcement deleted.');
    }
}
