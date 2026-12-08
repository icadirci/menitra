<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Enums\ContactSubject;
use App\Enums\FaqPlacement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Marketing\ContactRequest;
use App\Services\Contact\ContactMessageSender;
use App\Services\Marketing\MarketingContent;
use App\Support\MarketingUrl;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ContactController extends Controller
{
    public const SENT_FLASH = 'contact_sent';

    public const PREFILL_MAX = 2000;

    public function show(Request $request, MarketingContent $content): View
    {
        return view('marketing.contact', [
            'contact' => $content->contactDetails(),
            'subjects' => ContactSubject::cases(),
            // ?subject=demo from the demo links preselects a topic; anything else is ignored.
            'selectedSubject' => is_string($subject = $request->query('subject')) ? ContactSubject::tryFrom($subject)?->value : null,
            // ?message= from the setup wizard's quote link prefills the message (escaped, capped); nothing is sent until the visitor submits.
            'prefilledMessage' => is_string($message = $request->query('message')) ? mb_substr(trim($message), 0, self::PREFILL_MAX) : '',
            'hasHomeFaq' => $content->faqs(FaqPlacement::Home)->isNotEmpty(),
            'sent' => (bool) session(self::SENT_FLASH),
        ]);
    }

    public function store(ContactRequest $request, ContactMessageSender $sender): RedirectResponse
    {
        if ($request->isSpam()) {
            // Same answer as a real submission, so bots learn nothing.
            Log::info('Contact form honeypot triggered.');
        } else {
            $sender->send($request->toMessage());
        }

        return redirect()->to(MarketingUrl::to('contact', fragment: 'contact-form'))->with(self::SENT_FLASH, true);
    }
}
