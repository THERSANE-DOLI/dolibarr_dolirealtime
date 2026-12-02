# Contributing

## Branches

| Branch | Role |
|---|---|
| `develop` | Daily work. The version is raised at each change (one Z per FIX, one Y per NEW). Nothing is published from it. |
| `X.Y` | A series, created from `develop` when it is frozen. Release candidate, then published versions. FIX or SEC only. |
| `rc` | Pointer on the newest `X.Y`, moved by the CI (`.github/workflows/rc.yml`). Never pushed by hand. |
| `stable` | Pointer on the highest published version, moved by the CI (`.github/release.sh`). Never pushed by hand. |

## Pull requests

- On `develop`, or on the branch `X.Y` of a series for a fix.
- Title starting with NEW, FIX, QUAL, SEC, DOC or PERF, then « : » and a short summary (checked by `pr-branch.yml`).
- The version of `core/modules/modDoliRealtime.class.php` raised and an entry in `ChangeLog.md` ending with ` - X.Y.Z`.
- Every PHP file of `dev/` and `test/` starts with `if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }`
  (checked by `php dev/check-cli-guard.php`).

## Freeze and publication (maintainers)

```sh
# Freeze a series: the branch X.Y starts from develop
git push origin develop:1.0

# A fix of the series: commit on X.Y (version Z raised), then bring it back into develop
dev/merge-series.sh 1.0 && git push origin develop

# Publish a version: a tag on its branch X.Y, equal to the version of the descriptor
git tag v1.0.0 origin/1.0 && git push origin v1.0.0
```

The tag starts `.github/workflows/release.yml`: GitHub release with the zip `module_dolirealtime-X.Y.Z.zip` (installable from
Dolibarr, Setup > Modules > Deploy an external module), notes taken from `ChangeLog.md`, marked Latest when it is the
highest version, then `stable` moved on it.
