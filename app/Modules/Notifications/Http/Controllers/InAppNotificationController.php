<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Models\InAppNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class InAppNotificationController extends Controller
{
    public function index(Request $request): View
    {
        $accountId = (int) $request->user()->getAuthIdentifier();

        return view('notifications::in-app.index', [
            'notifications' => InAppNotification::query()->where('recipient_account_id', $accountId)
                ->latest('created_at')->latest('id')->paginate(20),
            'unreadCount' => InAppNotification::query()->where('recipient_account_id', $accountId)->whereNull('read_at')->count(),
        ]);
    }

    public function markRead(Request $request, int $notification): RedirectResponse
    {
        $item = InAppNotification::query()->where('recipient_account_id', (int) $request->user()->getAuthIdentifier())
            ->whereKey($notification)->firstOrFail();
        if ($item->read_at === null) {
            $item->forceFill(['read_at' => now()])->save();
        }

        return redirect()->route('notifications.index')->with('status', 'تم تحديث حالة الإشعار.');
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        InAppNotification::query()->where('recipient_account_id', (int) $request->user()->getAuthIdentifier())
            ->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);

        return redirect()->route('notifications.index')->with('status', 'تم تحديد الإشعارات كمقروءة.');
    }
}
