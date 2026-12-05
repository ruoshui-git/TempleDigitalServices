<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Http\Middleware\DeskStaff;
use App\Models\ExternalApp;
use App\ServiceDesk\DeskError;
use App\ServiceDesk\DeskJson;
use App\ServiceDesk\ExternalPresentation;
use App\ServiceDesk\ExternalSettings;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ExternalSettingsController
{
    public function index(Request $request): Response
    {
        $admin = DeskStaff::actor($request)->role === StaffRole::Admin;

        return Inertia::render('External/Settings', [
            'apps' => ExternalSettings::list($admin),
            'usesDemoMockLink' => static fn(): bool => (
                $admin
                && config('tds.demo')
                && ExternalApp::query()->whereKey(ExternalPresentation::MOCK_KEY)->whereNull('url')->exists()
            ),
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        $actor = DeskStaff::admin($request);

        return self::save($request, static fn() => ExternalSettings::create($actor, DeskJson::read($request)));
    }

    public function edit(Request $request, string $key): RedirectResponse
    {
        $actor = DeskStaff::admin($request);

        return self::save($request, static fn() => ExternalSettings::edit($actor, $key, DeskJson::read($request)));
    }

    /** @param Closure(): void $write */
    private static function save(Request $request, Closure $write): RedirectResponse
    {
        try {
            $write();
        } catch (ValidationException $error) {
            if (!$request->inertia()) {
                throw $error;
            }

            return redirect()->route('desk.external.index', status: 303)->withErrors($error->errors());
        } catch (DeskError $error) {
            if (!$request->inertia() || $error->codeName !== 'E-EXTERNAL-BLOCKED') {
                throw $error;
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => $error->getMessage()]);

            return redirect()->route('desk.external.index', status: 303);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('desk.external_settings_saved')]);

        return redirect()->route('desk.external.index', status: 303);
    }
}
