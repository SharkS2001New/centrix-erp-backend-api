<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Organization;
use App\Models\User;
use App\Support\StoredPublicFile;
use App\Support\UploadedImageProcessor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class OrganizationController extends BaseResourceController
{
    protected function modelClass(): string
    {
        return Organization::class;
    }

    protected function scopesByOrganization(): bool
    {
        return false;
    }

    protected function findScopedModel(Request $request, string $id, ?string $nestedId = null): Organization
    {
        $resourceId = $this->resolveResourceId($id, $nestedId);

        /** @var User $user */
        $user = $request->user();

        if ($user->is_super_admin) {
            return Organization::query()->findOrFail($resourceId);
        }

        if ((int) $resourceId !== (int) $user->organization_id) {
            abort(403, 'You can only view your own organization.');
        }

        return Organization::query()->findOrFail($resourceId);
    }

    public function index(Request $request)
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->is_super_admin) {
            return parent::index($request);
        }

        return response()->json(
            Organization::query()->where('id', $user->organization_id)->paginate(1),
        );
    }

    public function show(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);

        return response()->json([
            'organization' => $this->formatOrganization($model),
        ]);
    }

    /** GET /api/v1/erp/organization/profile — current tenant company profile */
    public function currentProfile(Request $request)
    {
        /** @var User $user */
        $user = $request->user();
        $orgId = (int) ($user->organization_id ?? 0);

        if ($orgId <= 0) {
            abort(403, 'No organization context.');
        }

        $model = $this->findScopedModel($request, (string) $orgId);

        return response()->json([
            'organization' => $this->formatOrganization($model),
        ]);
    }

    /** PATCH /api/v1/erp/organization/profile — update current tenant company profile */
    public function updateCurrentProfile(Request $request)
    {
        return $this->update($request, (string) $this->currentOrganizationId($request));
    }

    /** POST /api/v1/erp/organization/logo */
    public function uploadCurrentLogo(Request $request)
    {
        return $this->uploadLogo($request, (string) $this->currentOrganizationId($request));
    }

    /** GET /api/v1/erp/organization/logo/file */
    public function currentLogoFile(Request $request)
    {
        return $this->logoFile($request, (string) $this->currentOrganizationId($request));
    }

    /** DELETE /api/v1/erp/organization/logo */
    public function deleteCurrentLogo(Request $request)
    {
        return $this->deleteLogo($request, (string) $this->currentOrganizationId($request));
    }

    protected function currentOrganizationId(Request $request): int
    {
        /** @var User $user */
        $user = $request->user();
        $orgId = (int) ($user->organization_id ?? 0);

        if ($orgId <= 0) {
            abort(403, 'No organization context.');
        }

        return $orgId;
    }

    public function update(Request $request, string $id)
    {
        /** @var User $user */
        $user = $request->user();
        $model = $this->findScopedModel($request, $id);

        if ($user->is_super_admin) {
            $rules = array_fill_keys(Organization::tenantManagedAttributes(), 'nullable');
            $rules['org_name'] = 'sometimes|string|max:200';
            $rules['org_email'] = 'sometimes|nullable|email|max:200';
            $rules['billing_email'] = 'sometimes|nullable|email|max:254';
            $rules['primary_tel'] = 'sometimes|string|max:45';
            $rules['org_address'] = 'sometimes|string|max:400';
            $rules['additional_info'] = 'nullable|string|max:2000';
            $rules['primary_color'] = ['nullable', 'string', 'max:9', 'regex:/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/'];
        } else {
            $rules = [
                'org_name' => 'sometimes|string|max:200',
                'org_email' => 'sometimes|nullable|email|max:200',
                'billing_email' => 'sometimes|nullable|email|max:254',
                'primary_tel' => 'sometimes|string|max:45',
                'secondary_tel' => 'nullable|string|max:45',
                'addn_tel1' => 'nullable|string|max:45',
                'addn_tel2' => 'nullable|string|max:45',
                'org_address' => 'sometimes|string|max:400',
                'additional_info' => 'nullable|string|max:2000',
                'org_pin' => 'nullable|string|max:45',
                'vat_regno' => 'nullable|string|max:50',
                'primary_color' => ['nullable', 'string', 'max:9', 'regex:/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/'],
            ];
        }

        $data = $request->validate($rules);

        if (array_key_exists('primary_color', $data)) {
            $data['primary_color'] = Organization::normalizePrimaryColor($data['primary_color']);
        }

        foreach (array_merge(
            Organization::immutableAttributes(),
            ['logo'],
            $user->is_super_admin ? [] : Organization::platformControlledAttributes(),
        ) as $field) {
            unset($data[$field]);
        }

        $oldValues = $model->getAttributes();
        $model->update($data);
        $model->refresh();

        if ($this->auditable()) {
            $this->auditLogger()->logModel(
                $user,
                'update',
                $model,
                $oldValues,
                $model->getAttributes(),
                $request,
            );
        }

        return response()->json([
            'organization' => $this->formatOrganization($model),
        ]);
    }

    /** POST /organizations/{id}/logo */
    public function uploadLogo(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);

        $request->validate([
            'image' => 'required|image|mimes:jpeg,jpg,png,webp|max:2048',
        ]);

        if (Organization::logoIsStoredFile($model->logo)) {
            Storage::disk('public')->delete($model->logo);
        }

        $stored = UploadedImageProcessor::forLogo()->storePublicImage(
            $request->file('image'),
            \App\Support\OrganizationPublicStorage::path($model, 'logo'),
        );

        $model->update(['logo' => $stored['path']]);

        return response()->json([
            'organization' => $this->formatOrganization($model->fresh()),
        ]);
    }

    /** GET /organizations/{id}/logo/file */
    public function logoFile(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);

        if (! Organization::logoIsStoredFile($model->logo)
            || ! StoredPublicFile::exists($model->logo)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return StoredPublicFile::response($model->logo, 'image/png', [
            // Stable URL is reused on replace — never serve a stale logo from browser/proxy cache.
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    /** DELETE /organizations/{id}/logo */
    public function deleteLogo(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);

        if (Organization::logoIsStoredFile($model->logo)) {
            Storage::disk('public')->delete($model->logo);
        }

        $model->update(['logo' => null]);

        return response()->json($this->formatOrganization($model->fresh()));
    }

    /** @return array<string, mixed> */
    protected function formatOrganization(Organization $org): array
    {
        return $org->toProfileArray();
    }
}
