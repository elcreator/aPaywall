# Tests

```sh
EVO_CORE_PATH_TEST=/path/to/evolution/core php /path/to/evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite runs against a five-level and a two-level configuration with codes other than those of the example. The
aFina consumers are tested against the aFina source from `AFINA_PATH_TEST` (or a sibling `aFina/` checkout). Without
it, those tests are skipped; `APAYWALL_REQUIRE_AFINA=1` turns a missing source into an error.
