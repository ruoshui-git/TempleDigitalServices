<?php

namespace App\Http\Controllers;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Services\MemberWorkflow;
use App\Http\Member\MemberHttp;
use App\Http\Middleware\MemberRequest;
use App\Models\Location;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SensitiveParameter;

final readonly class MemberPageController
{
    public function __construct(
        private MemberWorkflow $workflow,
    ) {}

    public function landing(string $slug): Response
    {
        $location = Location::query()
            ->where('slug', $slug)
            ->where('active', true)
            ->first() ?? ContractError::Scope->fail();

        return self::page('landing', ['slug' => $location->slug, 'location_name' => $location->name]);
    }

    public function receipt(Request $request): Response
    {
        return self::page('receipt', $this->workflow->receipt(
            MemberHttp::token($request),
            MemberRequest::locale($request),
        ));
    }

    public function receiptAlias(Request $request, string $id): RedirectResponse
    {
        $this->workflow->receipt(MemberHttp::token($request), MemberRequest::locale($request), $id);

        return redirect('/s/receipt', 303);
    }

    public function fix(Request $request): Response
    {
        return self::page('fix', $this->workflow->fix(MemberHttp::token($request)));
    }

    public function continue(#[SensitiveParameter] string $token): Response
    {
        // Visiting the page does not look up or exercise the link credential.
        return self::page('continue');
    }

    public function redeem(Request $request): RedirectResponse
    {
        $data = Input::object(MemberHttp::json($request), ['token']);
        $token = $data['token'];
        if (!is_string($token)) {
            Input::invalid('token');
        }
        $credential = $this->workflow->redeem($token);

        return redirect('/s/fix', 303)->withCookie(MemberHttp::cookie($request, $credential));
    }

    /** @param array<string, mixed> $data */
    public static function page(string $screen, array $data = [], int $status = 200): Response
    {
        return response()->view('member.app', ['page' => ['screen' => $screen, ...$data]], $status);
    }
}
