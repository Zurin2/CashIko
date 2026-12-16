<?php

namespace App\Http\Controllers;

use App\Services\AssistantService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Assistant (§8.12): premium chat kept server-side via AssistantService. */
class AssistantController extends Controller
{
    public function index(Request $request)
    {
        $business = $request->user()->business;
        if ($business->plan !== 'premium') {
            return redirect()->to('/pricing')->with('error', __('Premium feature.'));
        }

        // created_at has second precision, so a question and its answer share a
        // timestamp; id breaks the tie and keeps the question above the answer.
        $messages = $business->chatMessages()->orderBy('created_at')->orderBy('id')->get()->map(
            fn ($m) => ['role' => $m->role, 'content' => $m->content, 'id' => $m->id]
        );

        return Inertia::render('Assistant/Index', ['messages' => $messages]);
    }

    public function ask(Request $request)
    {
        $business = $request->user()->business;
        if ($business->plan !== 'premium') {
            return redirect()->to('/assistant')->with('error', __('Premium feature.'));
        }

        $data = $request->validate(['question' => 'required|string|max:400']);

        // Respect the branch picked in the top bar; an unknown or closed branch
        // falls back to the whole business.
        $branchId = $request->integer('branch') ?: null;
        if ($branchId) {
            $branchId = $business->branches()->where('is_active', true)->find($branchId)?->id;
        }

        $answer = app(AssistantService::class)->answer($business, $data['question'], $branchId);

        $business->chatMessages()->createMany([
            ['role' => 'user', 'content' => $data['question']],
            ['role' => 'assistant', 'content' => $answer],
        ]);

        return redirect()->to($branchId ? '/assistant?branch='.$branchId : '/assistant');
    }

    public function clear(Request $request)
    {
        $business = $request->user()->business;
        $business->chatMessages()->get()->each->delete();

        return redirect()->to('/assistant')->with('success', __('Chat history cleared.'));
    }
}
