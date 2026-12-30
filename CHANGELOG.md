# Changelog

## 0.1.0 (2026-12-30)

First tagged release. Require `^0.1` instead of `dev-master`.

### Security

- The cache file of a resized image can no longer leave its folder. `position`, `canvasX` and `canvasY` from
  the URL and the stored extension went into its name unchecked, so a crafted address could write a copy of an
  uploaded file somewhere else. **Update as soon as you can**; every earlier commit is affected.
- The warehouse asks the configured file model whether a file may be read. It always asked the package's own
  model, so a `canBeAccessedBy()` in your model had no effect.

### Fixed

- `files:cleanup` skipped files once there were more than 1000, deleted everything on `--days=<text>`, and
  ignored the configured model.
- Resized copies are removed with their file and when its contents change.
- Attached files are detached, replaced and reordered in apps with a morph map, too.
- A file model with another class name than `File` works.
- `Filable::ordered()` sorts on MySQL.
- A chunk outside the announced number is refused (422) instead of completing the upload.
- `../` in a warehouse path answers 404, and `size[]=`, `position[]=` or `canvasX[]=` count as not sent. Both
  were a 500.

### Tests

- Every line of `src/` has a test. `composer test:coverage` fails below 100 %, also on GitHub at every push.
