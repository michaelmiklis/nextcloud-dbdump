# SPDX-License-Identifier: AGPL-3.0-or-later
app = dbdump
files = appinfo css img js l10n lib templates CHANGELOG.md LICENSE README.md

.PHONY: dist l10n test clean

# The link provides the top-level directory name inside the archive
dist:
	mkdir -p build
	ln -sfn .. build/$(app)
	COPYFILE_DISABLE=1 tar --no-xattrs -chzf build/$(app).tar.gz -C build $(addprefix $(app)/,$(files))

# Generates all other translation files from l10n/de.json
l10n:
	cp l10n/de.json l10n/de_DE.json
	for lang in de de_DE; do node -e 'const l = JSON.parse(require("fs").readFileSync("l10n/de.json", "utf8")); console.log("OC.L10N.register(\n    \"$(app)\",\n    " + JSON.stringify(l.translations, null, 4) + ",\n" + JSON.stringify(l.pluralForm) + ");")' > l10n/$$lang.js; done

test:
	php tests/unit/run.php

clean:
	rm -f build/$(app) build/$(app).tar.gz
