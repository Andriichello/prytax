<?php

namespace PryTax\Http\Controllers;

use Core\Http\Controllers\UserController as CoreUserController;
use Core\Http\Requests\Crud\StoreRequest;
use Core\Http\Requests\Users\ResendInvitationRequest;
use Core\Http\Responses\ApiResponse;
use PryTax\Services\Setup\SingleOrganization;

/**
 * Class UserController.
 *
 * api-core's users of the organization. In one person's installation (builds.md §1.4), an owner, whose e-mail is made
 * up, sets their own before inviting anyone (a 422 of `own_email`): once the person joins, signing in asks for it.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Http\Controllers
 */
class UserController extends CoreUserController
{
    /**
     * Handle the `store` operation: invite a person.
     *
     * @param StoreRequest $request
     *
     * @return ApiResponse
     */
    protected function handleStore(StoreRequest $request): ApiResponse
    {
        app(SingleOrganization::class)->ensureMayInvite($this->managerOf($request));

        return parent::handleStore($request);
    }

    /**
     * Handle the `resendInvitation` operation.
     *
     * @param ResendInvitationRequest $request
     *
     * @return ApiResponse
     */
    protected function handleResendInvitation(ResendInvitationRequest $request): ApiResponse
    {
        app(SingleOrganization::class)->ensureMayInvite($this->managerOf($request));

        return parent::handleResendInvitation($request);
    }
}
