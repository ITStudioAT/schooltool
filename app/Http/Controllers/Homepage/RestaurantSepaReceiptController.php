<?php

namespace App\Http\Controllers\Homepage;

use App\Services\RestaurantSepaArchive;
use App\Services\RestaurantSepaMandatePdfService;
use App\Services\RestaurantSepaReceiptAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

class RestaurantSepaReceiptController
{
    public function __construct(
        private readonly RestaurantSepaReceiptAccess $access,
        private readonly RestaurantSepaMandatePdfService $pdfs,
        private readonly RestaurantSepaArchive $archive,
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

        return redirect()->to(RestaurantSepaReceiptAccess::url($mandate), headers: RestaurantSepaMandatePdfService::PRIVATE_HEADERS);
    }

    public function receipt(Request $request, string $flowUuid): Response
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

        $operation = $request->post('operation', 'preview');
        $action = $request->post('action', 'confirm');
        if (! in_array($operation, ['preview', 'archive'], true) || ! in_array($action, ['confirm', 'send-code'], true)) {
            return $this->page($request, $factor, 'Wählen Sie, wie Sie den Beleg öffnen möchten.', 422);
        }

        $password = $request->post('password');
        if (! is_string($password) || strlen($password) > 1024 || ! Hash::check($password, $user->getAuthPassword())) {
            return $this->page($request, $factor, 'Das Kennwort ist nicht korrekt.', 422, $operation);
        }
        if ($action === 'send-code') {
            if ($factor !== 'email') {
                return $this->page($request, $factor, 'Bestätigen Sie den Beleg mit Ihrer Authenticator-App.', 422, $operation);
            }
            $this->access->sendCode($request, $user, $mandate, $operation);

            return $this->page($request, $factor, 'Ein Bestätigungscode wurde versandt.', operation: $operation);
        }

        $code = $request->post('code');
        if (! is_string($code) || ! preg_match('/\A[0-9]{6}\z/', $code) || ! $this->access->verify($request, $user, $mandate, $operation, $code)) {
            return $this->page($request, $factor, 'Der Bestätigungscode ist falsch oder abgelaufen.', 422, $operation);
        }

        return $operation === 'preview'
            ? $this->page($request, 'preview', document: $this->pdfs->previewHtml($mandate))
            : $this->page($request, 'archive', archive: $this->archive->create($mandate));
    }

    private function page(
        Request $request,
        string $stage,
        ?string $message = null,
        int $status = 200,
        string $operation = 'preview',
        #[SensitiveParameter] ?string $document = null,
        #[SensitiveParameter] ?array $archive = null,
    ): Response {
        return response()->view('homepage.restaurantSepaReceipt', [
            'action' => '/'.$request->path().'?'.$request->server('QUERY_STRING'),
            'stage' => $stage,
            'message' => $message,
            'operation' => $operation,
            'document' => $document,
            'archive' => $archive,
            'expiresIn' => RestaurantSepaMandatePdfService::PREVIEW_SECONDS,
        ], $status, RestaurantSepaMandatePdfService::PRIVATE_HEADERS);
    }
}
