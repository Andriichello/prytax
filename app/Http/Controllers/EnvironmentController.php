<?php

namespace PryTax\Http\Controllers;

use Core\Http\Responses\ApiResponse;
use PryTax\Helpers\Desktop;
use PryTax\Services\Setup\SingleOrganization;

/**
 * Class EnvironmentController.
 *
 * Where the SPA runs (`GET environment`): in the desktop app's window, it saves files through native dialogs and
 * asks the owner to keep the recovery kit (builds.md §4.2).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Http\Controllers
 */
class EnvironmentController extends Controller
{
    /**
     * Tell whether the SPA runs in the desktop app, whether the installation is one person's (builds.md §1.4), whether
     * its e-mails reach anyone, and whether an owner hands the invitations over instead.
     *
     * @param SingleOrganization $single
     *
     * @return ApiResponse
     */
    public function show(SingleOrganization $single): ApiResponse
    {
        return ApiResponse::ok(['data' => [
            'desktop' => Desktop::isRunning(),
            'single_organization' => $single->isOn(),
            'sends_mail' => $single->sendsMail(),
            'hands_invitations_over' => $single->handsInvitationsOver(),
        ]]);
    }
}
