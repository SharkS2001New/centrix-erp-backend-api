# Work log — migrate Job ImagePullBackOff

Date: 2026-12-23
Topic: Production alert for `centrix-erp-backend-api-migrate-467-mqln8`

## Alert

`[FIRING:1] Centrix Kubernetes Container Waiting Critical` for pod
`centrix-erp-backend-api-migrate-467-mqln8` in `prod-centrixerp-v2`,
reason `ImagePullBackOff`, image
`ghcr.io/sharks2001new/centrix-erp-backend-api:sha-2814569`.

## Findings

- `sha-2814569` is backend `main`/`master` HEAD
  `2814569029dd67b1bf3d0566404a990822fb461f`
  (`feat: add service payment rules, supplier service material debts, and casual laborer loans/statements`).
- Docker Publish succeeded twice for that SHA:
  - `master` run `51363448291`, build+push finished 2026-12-23 15:13:42Z, then dispatched deploy.
  - `main` run `51366495765`, cache-hit build+push finished 15:17:48Z, then dispatched deploy again.
- `centrixerpk3setup` `origin/main` is `496c4b1`
  (`chore(backend-image-published): bump image tag to sha-2814569`, 16:14:12 +0100).
  Backend, worker, scheduler, and reverb values all pin `sha-2814569`.
  Previous backend tag was `sha-f2bf242` (`464b534`, 11:56:58 +0100).
- The migrate workload is a Helm `pre-install,pre-upgrade` hook. Chart pull
  policy is `Always`. The Job uses `imagePullSecrets: github-docker-creds`.
  `helm upgrade --atomic --timeout 10m` waits on this hook, so a failed pull
  blocks the API rollout.
- Hook delete policy is `before-hook-creation,hook-succeeded`. A failed
  migrate Job is not deleted on hook failure, so the `ImagePullBackOff` pod
  can keep the alert firing after Helm times out or rolls back.
- GHCR rejects anonymous pulls (`401 authentication required`). The package
  is private. GitHub Packages/Actions status was operational at 15:34Z.
- `https://api.centrixerp.co.ke/api/v1/health` returned
  `{"ok":true,...,"app":true,"database":true,"redis":true}` at 15:42Z and
  again later in the investigation. Live traffic is still being served,
  consistent with old API pods remaining up while the new image cannot start.
- This environment has no `kubectl`, `helm`, kubeconfig, or SSH alias for
  `centrix-app`. `gh` is not logged in. Live pod events were not retrieved,
  so the kubelet message (`unauthorized` vs `manifest unknown` vs disk /
  network) is still unconfirmed.

## Interpretation

This is an image-pull failure, not a Laravel migration SQL failure. The
container never started, so `php artisan migrate --force` did not run.

The publish and Helm tag bump succeeded, GitHub Packages was healthy, and
the same pull secret worked for `sha-f2bf242` earlier the same day. The
remaining cluster-side causes, in likely order, are:

1. Node cannot authenticate to GHCR (`github-docker-creds` missing, expired,
   or rejected).
2. The node cannot fetch `sha-2814569` (not found / registry error) despite
   the successful publish jobs.
3. Node disk, containerd, or network error while pulling.

Confirm with:

```
kubectl -n prod-centrixerp-v2 describe pod centrix-erp-backend-api-migrate-467-mqln8
kubectl -n prod-centrixerp-v2 get secret github-docker-creds
kubectl -n prod-centrixerp-v2 get pods -l app.kubernetes.io/name=centrix-erp-backend-api
```

Read the `Failed to pull image` event. Do not print Secret data.

## What was not changed

No production write, Helm rollback, secret rotation, commit, or push.
