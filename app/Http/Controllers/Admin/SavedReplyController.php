<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SavedReply;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Saved replies: answers staff write once and insert into a ticket reply with one click.
 */
class SavedReplyController extends Controller
{
    public function index(): View
    {
        return view('admin.saved-replies.index', [
            'replies' => SavedReply::query()->orderBy('title')->orderBy('id')->get(),
            // Written out as staff type them: {{ client.first_name }}.
            'placeholders' => array_map(fn (string $name): string => '{{ '.$name.' }}', SavedReply::PLACEHOLDERS),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        SavedReply::create($this->validated($request));

        return back()->with('status', __('Saved reply added.'));
    }

    public function update(Request $request, SavedReply $savedReply): RedirectResponse
    {
        $savedReply->update($this->validated($request));

        return back()->with('status', __('Saved reply saved.'));
    }

    public function destroy(SavedReply $savedReply): RedirectResponse
    {
        $savedReply->delete();

        return back()->with('status', __('Saved reply deleted.'));
    }

    /**
     * @return array{title: string, body: string}
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'body' => ['required', 'string', 'max:20000'],
        ]);
    }
}
