param([switch]$Remaining)
$ErrorActionPreference='Stop'
$qa=$PSScriptRoot
$plugin=(Resolve-Path (Join-Path $qa '../..')).Path
$original='C:\Users\Belyazid\Desktop\image\Mrhbazhni\mrhbazhni-staging'
$baseline='C:\Users\Belyazid\.codex\visualizations\2026\05\19\019e40e9-9b5c-7103-bc45-f10fc5b8a926\MRHBA-FINAL-02-evidence\baseline-city-booking-transaction.php'
$tag=[guid]::NewGuid().ToString('N').Substring(0,10)
$network="final02-net-$tag";$volume="final02-core-$tag";$db="final01-db-$tag";$web="final01-web-$tag"
$url='http://127.0.0.1:8080'
$archive=Join-Path ([IO.Path]::GetTempPath()) "mrhba-final02-$tag.tar.gz"
function D { & docker @args; if($LASTEXITCODE){throw "Docker command failed: $($args[0])"} }
try {
    $core=@('wp-admin','wp-includes','index.php','wp-load.php','wp-settings.php','wp-blog-header.php','wp-login.php','wp-activate.php','wp-signup.php','wp-cron.php','wp-mail.php','wp-links-opml.php','wp-comments-post.php','wp-trackback.php','xmlrpc.php','wp-content/plugins/woocommerce')
    & tar.exe -czf $archive -C $original @core
    if($LASTEXITCODE){throw 'Public core/Woo QA archive failed'}
    D network create --internal --label "mrhba.final02=$tag" $network
    D volume create --label "mrhba.final02=$tag" $volume
    D run -d --pull never --name $db --label "mrhba.final02=$tag" --network $network --tmpfs '/var/lib/mysql:rw,size=1g' --env MARIADB_ROOT_PASSWORD=final01-disposable-only --env MARIADB_DATABASE=final01_qa mariadb:11.8
    $ready=$false
    for($i=0;$i -lt 60;$i++) { & docker exec $db mariadb-admin ping -uroot -pfinal01-disposable-only --silent 2>$null; if(!$LASTEXITCODE){$ready=$true;break}; Start-Sleep -Seconds 1 }
    if(!$ready){throw 'Owned QA DB did not become ready'}
    D run --rm --pull never --network none --entrypoint sh --mount "type=volume,source=$volume,target=/dest" --mount "type=bind,source=$archive,target=/core.tar.gz,readonly" --mount "type=bind,source=$plugin,target=/source,readonly" --mount "type=bind,source=$baseline,target=/baseline.php,readonly" wordpress:php8.3-apache -c 'set -e; tar -xzf /core.tar.gz -C /dest; mkdir -p /dest/wp-content/plugins /dest/wp-content/themes /dest/wp-content/mu-plugins; cp -a /usr/src/wordpress/wp-content/themes/. /dest/wp-content/themes/; cp -a /source /dest/wp-content/plugins/city-tours-booking; mkdir -p /dest/wp-content/plugins/city-tours-booking/admin/config; cp /source/tests/final-01/config/database-config.php /dest/wp-content/plugins/city-tours-booking/admin/config/database-config.php; cp /source/tests/final-01/wp-config-fixture.php /dest/wp-config.php; cp /source/tests/final-02/mu-fixture.php /dest/wp-content/mu-plugins/final02.php; cp /baseline.php /dest/wp-content/plugins/city-tours-booking/includes/class-city-booking-transaction.php'
    D run -d --pull never --read-only --name $web --label "mrhba.final02=$tag" --network $network --tmpfs '/tmp:rw,size=256m' --mount "type=volume,source=$volume,target=/var/www/html" --mount "type=bind,source=$plugin,target=/source,readonly" --env FINAL01_QA=1 --env "FINAL01_URL=$url" --env "WORDPRESS_DB_HOST=$db" --env PHP_CLI_SERVER_WORKERS=4 --workdir /var/www/html wordpress:php8.3-apache php -S 0.0.0.0:8080 wp-content/plugins/city-tours-booking/tests/final-01/router.php
    D exec $web php wp-content/plugins/city-tours-booking/tests/final-01/install.php
    D exec $web php wp-content/plugins/city-tours-booking/tests/final-01/seed.php
    D exec $web php -r 'require "wp-load.php"; CityToursExternalDB::get_connection()->query("DROP TABLE tour_departures"); foreach(glob(ABSPATH."wp-content/themes/*/style.css") as $f){$t=basename(dirname($f));update_option("template",$t);update_option("stylesheet",$t);break;} echo "WP=".get_bloginfo("version")." WC=".WC_VERSION." PHP=".PHP_VERSION." DB=".CityToursExternalDB::get_connection()->server_info.PHP_EOL;'
    if(!$Remaining){D exec $web php wp-content/plugins/city-tours-booking/tests/final-02/baseline-qa.php}
    D exec $web sh -c 'cp /source/includes/class-city-booking-transaction.php wp-content/plugins/city-tours-booking/includes/class-city-booking-transaction.php'
    $phase=@(if($Remaining){'--remaining'})
    & 'C:\Program Files\nodejs\node.exe' (Join-Path $qa 'integration.cjs') $web @phase
    if($LASTEXITCODE){throw 'Focused HTTP qualification failed'}
    D exec $web php wp-content/plugins/city-tours-booking/tests/final-02/schema-qa.php
    D exec $web sh -c 'php -l /source/includes/class-city-tour-schema-compatibility.php && php -l /source/includes/class-city-booking-transaction.php && php -l /source/admin/includes/seasonal-pricing/seasonal-core.php'
    $logs=& docker exec $web php -r 'echo file_get_contents("/tmp/final01-wp.log");' | Out-String
    if($logs.Contains('MUST_NOT_LOG')){throw 'Driver error leaked synthetic confidential detail'}
    if($logs -notmatch '"query_id":"[a-f0-9]{16}".*"sqlstate":"45000".*"errno":1644'){throw 'Expected sanitized native SQL diagnostic missing'}
    'SQL_DIAGNOSTICS_SANITIZED=PASS'
} finally {
    foreach($name in @($web,$db)) {
        $owner=& docker inspect --format '{{ index .Config.Labels "mrhba.final02" }}' $name 2>$null
        if($owner -eq $tag){ & docker rm -f $name | Write-Output }
    }
    $owner=& docker volume inspect --format '{{ index .Labels "mrhba.final02" }}' $volume 2>$null
    if($owner -eq $tag){ & docker volume rm $volume | Write-Output }
    $owner=& docker network inspect --format '{{ index .Labels "mrhba.final02" }}' $network 2>$null
    if($owner -eq $tag){ & docker network rm $network | Write-Output }
    "OWNED_QA_RESOURCES_CLEANED=$tag"
    $tempRoot=[IO.Path]::GetFullPath([IO.Path]::GetTempPath())
    $resolved=[IO.Path]::GetFullPath($archive)
    if(!$resolved.StartsWith($tempRoot,[StringComparison]::OrdinalIgnoreCase) -or [IO.Path]::GetFileName($resolved) -ne "mrhba-final02-$tag.tar.gz"){throw 'Unexpected QA archive path'}
    if(Test-Path -LiteralPath $resolved){Remove-Item -LiteralPath $resolved}
}
