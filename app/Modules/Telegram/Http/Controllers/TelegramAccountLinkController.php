<?php

namespace App\Modules\Telegram\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Telegram\Application\TelegramAccountLinkingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class TelegramAccountLinkController extends Controller
{
    public function start(Request $request, TelegramAccountLinkingService $linking): RedirectResponse
    {
        $data = $linking->start((int) $request->user()->getAuthIdentifier());
        return back()->with('telegram_link', $data);
    }

    public function cancel(Request $request, TelegramAccountLinkingService $linking): RedirectResponse
    {
        $linking->cancel((int) $request->user()->getAuthIdentifier());

        return back()->with('status', 'تم إلغاء عملية ربط تيليجرام.');
    }

    public function unlink(Request $request, TelegramAccountLinkingService $linking): RedirectResponse
    {
        $linking->unlink((int) $request->user()->getAuthIdentifier());

        return back()->with('status', 'تم إلغاء ربط تيليجرام.');
    }
}
