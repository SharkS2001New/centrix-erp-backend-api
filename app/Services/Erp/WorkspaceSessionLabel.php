<?php

namespace App\Services\Erp;

use App\Services\Auth\UserLoginChannelService;

class WorkspaceSessionLabel
{
    public static function for(
        ?string $workspaceId,
        ?string $loginChannel,
        ?string $industry = null,
        ?string $computerId = null,
    ): string {
        $workspaceId = is_string($workspaceId) ? trim($workspaceId) : '';
        $loginChannel = is_string($loginChannel) ? strtolower(trim($loginChannel)) : '';
        $industry = is_string($industry) ? strtolower(trim($industry)) : null;
        $computerId = is_string($computerId) ? trim($computerId) : '';

        // Native phone app uses ASMOBILE_. The PWA uses CentrixERPAsmobileapp.
        $computerKey = strtoupper($computerId);
        if (str_starts_with($computerKey, 'ASMOBILE_')) {
            return 'CentrixAsMobile-Native';
        }
        if (str_starts_with($computerKey, 'CENTRIXERPASMOBILEAPP')) {
            return 'CentrixAsMobile-PWA';
        }

        // Driving School product branding: the web shell is CentrixDriving and its manager
        // app is CentrixManagersApp (the shared Manager app keeps its own label elsewhere).
        if ($industry === 'driving') {
            if ($loginChannel === UserLoginChannelService::MANAGER) {
                return 'CentrixManagersApp';
            }
            if (in_array($workspaceId, ['', 'driving', 'backoffice', 'pos'], true)) {
                return 'CentrixDriving';
            }
        }

        // Dedicated mobile apps: channel label wins over any leftover web workspace id.
        if ($loginChannel === UserLoginChannelService::CENTRIX_AS_MOBILE) {
            return 'CentrixAsMobile';
        }
        if ($loginChannel === UserLoginChannelService::MOBILE) {
            return 'CentrixFieldSales';
        }
        if ($loginChannel === UserLoginChannelService::MANAGER) {
            return 'Centrix Manager';
        }

        // Stale retail workspace ids on hospitality tenants.
        if ($industry === 'hospitality' && ($workspaceId === '' || $workspaceId === 'backoffice' || $workspaceId === 'pos')) {
            $workspaceId = $workspaceId === 'pos' ? 'hotel_bar_pos' : '';
        }

        if ($workspaceId !== '') {
            $label = config("erp_workspaces.{$workspaceId}.label");
            if (is_string($label) && $label !== '') {
                return $label;
            }
        }

        return match ($loginChannel) {
            'pos' => $industry === 'hospitality'
                ? (string) config('erp_workspaces.hotel_bar_pos.label', 'Hotel POS')
                : (string) config('erp_workspaces.pos.label', 'External POS'),
            default => $industry === 'hospitality'
                // Without an active workspace, prefer Hotel Backoffice over retail "Backoffice".
                ? (string) config('erp_workspaces.hospitality_backoffice.label', 'Hotel Backoffice')
                : (string) config('erp_workspaces.backoffice.label', 'Backoffice'),
        };
    }
}
