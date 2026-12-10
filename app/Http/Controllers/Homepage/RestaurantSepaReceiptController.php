<?php

namespace App\Http\Controllers\Homepage;

use App\Services\RestaurantSepaMandatePdfService;
use App\Services\RestaurantSepaReceiptAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RestaurantSepaReceiptController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly RestaurantSepaReceiptAccess $access,
        private readonly RestaurantSepaMandatePdfService $pdfs,
    ) {}

    public function current(Request $request): Response|RedirectResponse
    {
        $user = $this->access->directOwner($request);
        if ($user === null) {
            return $this->page($request, 'guest');
        }

        $mandate = $this->access->receipts($user)->latest('confirmed_at')->latest('id')->first();
        if ($mandate === null) {
            return $this->page($request, 'missing', status: 404);
        }

        return redirect()->to(RestaurantSepaReceiptAccess::url($mandate), headers: self::HEADERS);
    }

    public function receipt(Request $request, string $flowUuid): Response|StreamedResponse
    {
        $user = $this->access->directOwner($request);
        if ($user === null) {
            return $this->page($request, 'guest');
        }

        $mandate = $this->access->receipts($user)->where('flow_uuid', $flowUuid)->firstOrFail();
        if (! $user->getAuthPassword()) {
            return $this->page($request, 'password', status: 428);
        }

        $factor = $this->access->factor($user);
        if ($factor === null) {
            return $this->page($request, 'unavailable', status: 428);
        }
        if (! $request->isMethod('POST')) {
            return $this->page($request, $factor);
        }

        $password = $request->post('password');
        if (! is_string($password) || strlen($password) > 1024 || ! Hash::check($password, $user->getAuthPassword())) {
            return $this->page($request, $factor, 'Das Kennwort ist nicht korrekt.', 422);
        }
        if ($factor === 'email' && $request->post('action') === 'send-code') {
            $this->access->sendCode($request, $user, $mandate);

            return $this->page($request, $factor, 'Ein Bestätigungscode wurde versandt.');
        }

        $code = $request->post('code');
        if (! is_string($code) || ! preg_match('/\A[0-9]{6}\z/', $code) || ! $this->access->verify($request, $user, $mandate, $code)) {
            return $this->page($request, $factor, 'Der Bestätigungscode ist falsch oder abgelaufen.', 422);
        }

        $bytes = $this->pdfs->createPdfContent($mandate);

        return response()->streamDownload(static function () use ($bytes): void {
            echo $bytes;
        }, $this->pdfs->filename($mandate), [
            ...self::HEADERS,
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($bytes),
        ]);
    }

    private function page(Request $request, string $stage, ?string $message = null, int $status = 200): Response
    {
        return response()->view('homepage.restaurantSepaReceipt', [
            'action' => '/'.$request->path().'?'.$request->server('QUERY_STRING'),
            'stage' => $stage,
            'message' => $message,
        ], $status, self::HEADERS);
    }
}
