#!/bin/bash

# ----------------------------------------------------------------------
# Helper script to run the tests of Kimai and plugins with PHPUnit
# ----------------------------------------------------------------------
# Usage:
#
# ./phpunit.sh [plugin] [params]
# [plugin] - name of the plugin to test (without "Bundle") or "core"
# [params] - additional parameters for PHPUnit, e.g. --filter testIndexAction
#
# Requires the test database, which is configured in phpunit.xml
# ----------------------------------------------------------------------

phpunit_plugin() {
	local name=$1
	shift

	# older plugins use "Tests" instead of "tests"
	local dir="var/plugins/${name}Bundle/tests/"
	if [ ! -d "$dir" ]; then
		dir="var/plugins/${name}Bundle/Tests/"
	fi
	if [ ! -d "$dir" ]; then
		echo "Plugin $name has no tests"
		return 0
	fi

	# the container is not rebuilt automatically, e.g. after changing the services or routes of the plugin
	rm -rf "var/cache/test/plugins/KimaiPlugin_${name}Bundle_${name}Bundle"

	vendor/bin/phpunit "$dir" "$@"
}

if [[ -n $1 ]]; then
	plugin=$1
	shift
	if [ -d "var/plugins/${plugin}Bundle/" ]; then
		phpunit_plugin "$plugin" "$@"
		exit
	elif [ "$plugin" == 'core' ]; then
		vendor/bin/phpunit tests/ "$@"
		exit
	else
		echo "Plugin $plugin not found"
		exit 1
	fi
fi

result=0

vendor/bin/phpunit tests/ || result=1

for dir in var/plugins/*Bundle/
do
	echo ""
	echo "=======> $dir <======="
	echo ""
	phpunit_plugin "$(basename "$dir" Bundle)" || result=1
done

exit $result
