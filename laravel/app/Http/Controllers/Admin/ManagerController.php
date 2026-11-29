<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Conflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreateManagerRequest;
use App\Http\Requests\Admin\ManagerListRequest;
use App\Http\Requests\Admin\SetManagerPermissionsRequest;
use App\Http\Requests\Admin\UpdateManagerRequest;
use App\Services\Auth\PermissionService;
use App\Services\Staff\ManagerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Manager account pages. Each route also carries a can:<permission> middleware;
 * ManagerService repeats the critical rules, so neither layer is the only guard.
 */
final class ManagerController extends Controller
{
    public function __construct(
        private readonly ManagerService $managers,
        private readonly PermissionService $permissions,
    ) {}

    public function index(ManagerListRequest $request): View
    {
        return view('admin.managers.index', [
            'managers' => $this->managers->paginate($request->pageSize(), $request->page())->withQueryString(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.managers.create', ['assignable' => $this->managers->assignableFor($request->user('admin'))]);
    }

    public function store(CreateManagerRequest $request): RedirectResponse
    {
        $manager = $this->managers->create(
            $request->user('admin'),
            $request->validated('user_identifier'),
            $request->validated('password'),
            $request->permissionKeys(),
        );

        return redirect()->route('admin.managers.show', $manager->id)
            ->with('status', 'Manager created. They must change the password at first sign-in.');
    }

    public function show(Request $request, string $manager): View
    {
        $account = $this->managers->find($manager);

        return view('admin.managers.show', [
            'manager' => $account,
            'granted' => $this->permissions->grantsFor($account),
            'assignable' => $this->managers->assignableFor($request->user('admin')),
        ]);
    }

    public function update(UpdateManagerRequest $request, string $manager): RedirectResponse
    {
        $this->managers->update($request->user('admin'), $manager, $request->changes());

        return redirect()->route('admin.managers.show', $manager)->with('status', 'Manager updated.');
    }

    public function deactivate(Request $request, string $manager): RedirectResponse
    {
        $this->managers->deactivate($request->user('admin'), $manager);

        return redirect()->route('admin.managers.show', $manager)->with('status', 'Manager deactivated. Their sessions have ended.');
    }

    public function reactivate(Request $request, string $manager): RedirectResponse
    {
        $this->managers->reactivate($request->user('admin'), $manager);

        return redirect()->route('admin.managers.show', $manager)->with('status', 'Manager reactivated.');
    }

    public function destroy(Request $request, string $manager): RedirectResponse
    {
        try {
            $this->managers->delete($request->user('admin'), $manager);
        } catch (Conflict $e) {
            return redirect()->route('admin.managers.show', $manager)->withErrors(['delete' => $e->getMessage()]);
        }

        return redirect()->route('admin.managers.index')->with('status', 'Manager deleted.');
    }

    public function setPermissions(SetManagerPermissionsRequest $request, string $manager): RedirectResponse
    {
        $this->managers->setPermissions($request->user('admin'), $manager, $request->permissionKeys());

        return redirect()->route('admin.managers.show', $manager)->with('status', 'Permissions saved.');
    }
}
