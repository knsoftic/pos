<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Services\ShopAssistantService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The floating assistant (#chat).
 *
 * ⚠️ OWNER ONLY, AND CHECKED HERE AS WELL AS IN THE VIEW.
 *
 * The view hides the button from everyone else, and that is presentation. This
 * is the lock. A cashier who opens the console and posts to this endpoint by
 * hand is not doing anything clever — and without this check they would get
 * the day's profit, which the whole permission system exists to keep from
 * them.
 *
 * Hiding a button is not a permission. The check lives where the data does.
 */
class ShopAssistantController extends Controller
{
    public function __construct(protected ShopAssistantService $assistant) {}

    /** The opening message and the questions on offer. */
    public function open(Request $request, TenantContext $tenant): JsonResponse
    {
        $this->assertOwner($request);

        return response()->json($this->assistant->greeting($tenant->business()?->name));
    }

    /** One question, answered. */
    public function ask(Request $request): JsonResponse
    {
        $this->assertOwner($request);

        $validated = $request->validate([
            'id' => ['required', 'string', 'max:40'],
        ]);

        $answer = $this->assistant->answer($validated['id']);

        /*
         | ⚠️ An unknown id is answered, not crashed on. The id comes from a
         | browser and a browser can send anything; a 500 here would turn a
         | stale open tab into an error page.
         */
        if ($answer === null) {
            return response()->json([
                'text' => 'Ye sawal mujhe samajh nahi aaya. Neeche se koi aur chunein.',
                'questions' => $this->assistant->questions(),
            ]);
        }

        return response()->json($answer + ['questions' => $this->assistant->questions()]);
    }

    /**
     * ⚠️ The owner, specifically — not a permission and not a role.
     *
     * A permission could be granted to an employee by mistake, and a role
     * could be edited into one. The owner is the one person who already sees
     * every figure this thing can say, so the assistant tells them nothing
     * new — it only saves them the clicking.
     */
    protected function assertOwner(Request $request): void
    {
        abort_unless((bool) $request->user()?->isOwner(), 403, 'This is for the business owner.');
    }
}
