<?php

namespace App\Http\Controllers\Shopping;

use App\Http\Controllers\Controller;
use App\Models\ShoppingListItem;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Each person's own shopping list (December 3 task, section 14). Nobody else sees it, the Owner included.
 */
class ShoppingListController extends Controller
{
    public function index(Request $request): Response
    {
        $items = ShoppingListItem::query()->ownedBy($request->user())
            // Bought lines go down, struck through.
            ->orderByRaw('bought_at IS NOT NULL')->orderByDesc('bought_at')->orderByDesc('id')->get();

        return Inertia::render('shopping/index', [
            'items' => $items->map(fn (ShoppingListItem $i) => [
                'id' => $i->id,
                'title' => $i->title,
                'quantity' => $i->quantity,
                'store' => $i->store,
                'bought' => $i->bought_at !== null,
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(self::rules(true));
        self::add($request->user(), $data['title'], $data['quantity'] ?? null, $data['store'] ?? null);

        return back();
    }

    public function update(Request $request, ShoppingListItem $item): RedirectResponse
    {
        $this->own($request->user(), $item);
        $data = $request->validate([...self::rules(false), 'bought' => ['sometimes', 'boolean']]);

        $item->fill(array_intersect_key($data, array_flip(['title', 'quantity', 'store'])));
        if (array_key_exists('bought', $data)) {
            $item->bought_at = $data['bought'] ? ($item->bought_at ?? now()) : null;
        }
        $item->save();

        return back();
    }

    public function destroy(Request $request, ShoppingListItem $item): RedirectResponse
    {
        $this->own($request->user(), $item);
        $item->delete();

        return back();
    }

    public function clearBought(Request $request): RedirectResponse
    {
        ShoppingListItem::query()->ownedBy($request->user())->whereNotNull('bought_at')->delete();

        return back();
    }

    /**
     * Adds a line (the screen and the assistant).
     */
    public static function add(User $user, string $title, ?string $quantity = null, ?string $store = null): ShoppingListItem
    {
        $item = new ShoppingListItem([
            'title' => mb_substr(trim($title), 0, 255),
            'quantity' => filled($quantity) ? mb_substr(trim((string) $quantity), 0, 50) : null,
            'store' => filled($store) ? mb_substr(trim((string) $store), 0, 100) : null,
        ]);
        $item->forceFill(['user_id' => $user->id])->save();

        return $item;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function rules(bool $creating): array
    {
        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'quantity' => ['nullable', 'string', 'max:50'],
            'store' => ['nullable', 'string', 'max:100'],
        ];
    }

    private function own(User $user, ShoppingListItem $item): void
    {
        // Someone else's line looks like no line at all.
        abort_unless($item->user_id === $user->id, 404);
    }
}
