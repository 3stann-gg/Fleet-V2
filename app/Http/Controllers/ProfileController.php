<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\AuditLogService;
use App\Services\UploadedPhotoStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    /**
     * Display the user's profile page.
     */
    public function edit(Request $request): View
    {
        $user = $request->user();

        abort_unless(
            $user->canViewModule('profile'),
            403
        );

        $profilePermissions = [
            'role' => $user->role,

            'canEditPersonal' => true,

            'canEditAdministrative' => $user->hasRole('it_admin'),

            'canAccessSettings' => $user->hasPermission('settings.view'),
        ];

        return view('profile.index', [
            'user' => $user,
            'profilePermissions' => $profilePermissions,
        ]);
    }

    /**
     * Serve the signed-in user's own profile photo.
     */
    public function photo(Request $request): StreamedResponse
    {
        return app(UploadedPhotoStorage::class)->response($request->user()->profile_photo);
    }

    /**
     * Update the user's profile information.
     */
    public function update(
        ProfileUpdateRequest $request
    ): RedirectResponse {
        $user = $request->user();

        abort_unless(
            $user->canViewModule('profile'),
            403
        );

        $validated = $request->validated();

        /*
        |--------------------------------------------------------------------------
        | Never Self-Edit Account Authorization Fields
        |--------------------------------------------------------------------------
        */
        unset(
            $validated['role'],
            $validated['status'],
            $validated['last_login_at'],
            $validated['email_verified_at'],
            $validated['email']
        );
        /*
        |--------------------------------------------------------------------------
        | Driver Name Protection
        |--------------------------------------------------------------------------
        */
        if ($user->hasRole('driver')) {
            unset(
                $validated['first_name'],
                $validated['last_name'],
                $validated['name'],
                $validated['mobile_number']
            );
        }
        /*
        |--------------------------------------------------------------------------
        | Administrative Profile Fields
        |--------------------------------------------------------------------------
        */
        if (! $user->hasRole('it_admin')) {
            unset(
                $validated['employee_id'],
                $validated['department'],
                $validated['job_title']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Remove profile photo if requested
        |--------------------------------------------------------------------------
        */
        if (
            $request->boolean(
                'remove_profile_photo'
            )
        ) {
            app(UploadedPhotoStorage::class)->delete($user->profile_photo);

            $user->profile_photo = null;
        }

        /*
        |--------------------------------------------------------------------------
        | Upload new profile photo
        |--------------------------------------------------------------------------
        */

        if (
            $request->hasFile(
                'profile_photo'
            )
        ) {
            $validated[
                'profile_photo'
            ] =
                app(UploadedPhotoStorage::class)
                    ->store($request->file('profile_photo'), 'profile-photos');

            app(UploadedPhotoStorage::class)->delete($user->profile_photo);
        } else {
            unset(
                $validated[
                    'profile_photo'
                ]
            );
        }

        unset(
            $validated[
                'remove_profile_photo'
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Email verification reset
        |--------------------------------------------------------------------------
        */
        /*
        if (
            isset(
                $validated['email']
            ) &&
            $validated['email'] !==
                $user->email
        ) {
            $user->email_verified_at =
                null;
        }
        */
        /*
        |--------------------------------------------------------------------------
        | Update allowed profile information
        |--------------------------------------------------------------------------
        */

        $user->fill(
            $validated
        );

        $user->save();

        return Redirect::route(
            'profile.edit'
        )->with(
            'status',
            'profile-updated'
        );
    }

    /**
     * Update the user's password.
     */
    public function updatePassword(
        Request $request
    ): RedirectResponse {
        $user = $request->user();

        abort_unless(
            $user->canViewModule('profile'),
            403
        );

        $validated =
            $request->validateWithBag(
                'updatePassword',
                [
                    'current_password' => [
                        'required',
                        'current_password',
                    ],

                    'password' => [
                        'required',
                        'string',
                        'min:8',
                        'confirmed',
                        'different:current_password',
                    ],
                ]
            );

        $user->update([
            'password' => Hash::make(
                $validated['password']
            ),
        ]);

        AuditLogService::log(
            module: 'Profile',
            action: 'Password Changed',
            description: 'Changed own account password.',
            record: $user
        );

        return Redirect::route(
            'profile.edit'
        )->with(
            'status',
            'password-updated'
        );
    }

    /**
     * Delete the user's account.
     */
    public function destroy(
        Request $request
    ): RedirectResponse {
        abort_if(
            $request->user()->hasRole('it_admin'),
            403,
            'IT Admin (Super Admin) accounts cannot delete themselves.'
        );

        $request->validateWithBag(
            'userDeletion',
            [
                'password' => [
                    'required',
                    'current_password',
                ],
            ]
        );

        $user =
            $request->user();

        /*
        |--------------------------------------------------------------------------
        | Delete stored profile photo
        |--------------------------------------------------------------------------
        */

        app(UploadedPhotoStorage::class)->delete($user->profile_photo);

        Auth::logout();

        $user->delete();

        $request
            ->session()
            ->invalidate();

        $request
            ->session()
            ->regenerateToken();

        return Redirect::to('/');
    }
}
