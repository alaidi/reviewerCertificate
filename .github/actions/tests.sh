#!/bin/bash

# The plugin's own tests inside PKP's continuous integration (sourced by
# pkp-github-actions from the OJS root): the browser tests, the unit tests run
# against OJS, then the stand-alone unit tests on mocks. None may be skipped
# because another failed, so the status of each is kept and the worst one is
# returned.

set +e
status=0
plugin=plugins/generic/reviewerCertificate

# The plugin is copied in after OJS was installed: register it and create its tables.
php lib/pkp/tools/installPluginVersion.php $plugin/version.xml

# PKP_CYPRESS_BROWSER: the Chrome 157 that pkp-github-actions sets up, as Chrome 158 breaks Cypress 12 (pkp/pkp-lib#13907)
npx cypress run --headless --browser "${PKP_CYPRESS_BROWSER:-chrome}" --config '{"specPattern":["plugins/generic/reviewerCertificate/cypress/tests/functional/*.cy.js"]}'
cypress=$?
[ $cypress -ne 0 ] && status=$cypress

php lib/pkp/lib/vendor/bin/phpunit --configuration lib/pkp/tests/phpunit.xml --no-coverage $plugin/tests/pkp
phpunit=$?
[ $phpunit -ne 0 ] && status=$phpunit

php lib/pkp/lib/vendor/bin/phpunit --configuration $plugin/phpunit.xml.dist
mocks=$?
[ $mocks -ne 0 ] && status=$mocks

echo "tests.sh: cypress=$cypress phpunit=$phpunit mocks=$mocks"
return $status
