$ErrorActionPreference='Stop'
$qa=$PSScriptRoot
$plugin=(Resolve-Path (Join-Path $qa '../..')).Path
$original='C:\Users\Belyazid\Desktop\image\Mrhbazhni\mrhbazhni-staging'
$tag=[guid]::NewGuid().ToString('N').Substring(0,10)
$network="final01-net-$tag"; $volume="final01-core-$tag"; $db="final01-db-$tag"; $web="final01-web-$tag"
$listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
$listener.Start(); $port=$listener.LocalEndpoint.Port; $listener.Stop()
$url="http://127.0.0.1:$port"
function D { & docker @args; if($LASTEXITCODE){throw "Docker command failed: $($args[0])"} }
try {
    D network create --internal --label "mrhba.final01=$tag" $network
    D volume create --label "mrhba.final01=$tag" $volume
    D run -d --pull never --name $db --label "mrhba.final01=$tag" --network $network --tmpfs '/var/lib/mysql:rw,size=1g' --env MARIADB_ROOT_PASSWORD=final01-disposable-only --env MARIADB_DATABASE=final01_qa mariadb:11.4
    for($i=0;$i -lt 60;$i++) {
        & docker exec $db mariadb-admin ping -uroot -pfinal01-disposable-only --silent 2>$null
        if(!$LASTEXITCODE){break}; Start-Sleep -Seconds 1
    }
    D run --rm --pull never --network none --entrypoint sh --mount "type=volume,source=$volume,target=/dest" --mount "type=bind,source=$original,target=/original,readonly" --mount "type=bind,source=$plugin,target=/source,readonly" wordpress:php8.3-apache -c 'set -e; cp -a /original/wp-admin /original/wp-includes /dest/; for f in index.php wp-load.php wp-settings.php wp-blog-header.php wp-login.php wp-activate.php wp-signup.php wp-cron.php wp-mail.php wp-links-opml.php wp-comments-post.php wp-trackback.php xmlrpc.php; do cp /original/$f /dest/$f; done; mkdir -p /dest/wp-content/plugins /dest/wp-content/themes /dest/wp-content/mu-plugins; cp -a /usr/src/wordpress/wp-content/themes/. /dest/wp-content/themes/; cp -a /source /dest/wp-content/plugins/city-tours-booking; mkdir -p /dest/wp-content/plugins/city-tours-booking/admin/config; cp /source/tests/final-01/config/database-config.php /dest/wp-content/plugins/city-tours-booking/admin/config/database-config.php; cp /source/tests/final-01/wp-config-fixture.php /dest/wp-config.php; cp /source/tests/final-01/mu-fixture.php /dest/wp-content/mu-plugins/final01.php; mkdir -p /dest/wp-content/plugins/woocommerce'
    D run --rm --pull never --network none --entrypoint sh --mount "type=volume,source=$volume,target=/dest" --mount "type=bind,source=$original\wp-content\plugins\woocommerce,target=/woo-source,readonly" wordpress:php8.3-apache -c 'cp -a /woo-source/. /dest/wp-content/plugins/woocommerce/'
    D run -d --pull never --read-only --name $web --label "mrhba.final01=$tag" --network $network -p "127.0.0.1:${port}:8080" --tmpfs '/tmp:rw,size=256m' --mount "type=volume,source=$volume,target=/var/www/html" --env FINAL01_QA=1 --env "FINAL01_URL=$url" --env "WORDPRESS_DB_HOST=$db" --env PHP_CLI_SERVER_WORKERS=4 --workdir /var/www/html wordpress:php8.3-apache php -d opcache.enable_cli=1 -S 0.0.0.0:8080 wp-content/plugins/city-tours-booking/tests/final-01/router.php
    D exec $web php wp-content/plugins/city-tours-booking/tests/final-01/install.php
    D exec $web php wp-content/plugins/city-tours-booking/tests/final-01/seed.php
    D exec $web php -r 'require "wp-load.php"; foreach(glob(ABSPATH."wp-content/themes/*/style.css") as $f){$t=basename(dirname($f)); update_option("template",$t);update_option("stylesheet",$t);break;} echo "WP=".get_bloginfo("version")." WC=".WC_VERSION.PHP_EOL;'
    & 'C:\Program Files\nodejs\node.exe' (Join-Path $qa 'integration.cjs') $url $web
    if($LASTEXITCODE){throw 'Integrated campaign failed'}
    D exec $web php wp-content/plugins/city-tours-booking/tests/final-01/domain-qa.php
    D exec $web php wp-content/plugins/city-tours-booking/tests/final-01/cart-failure-qa.php
    & 'C:\Program Files\nodejs\node.exe' (Join-Path $qa 'widget-qa.cjs')
    if($LASTEXITCODE){throw 'Widget campaign failed'}
    D exec $web php -r '$root="wp-content/plugins/city-tours-booking/"; foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f){if($f->getExtension()==="php" && (str_contains($f->getPathname(),"final-01") || str_contains($f->getPathname(),"class-city-booking-transaction"))){passthru("php -l ".escapeshellarg($f->getPathname()),$code);if($code)exit($code);}}'
} finally {
    & docker logs $web --tail 20 2>&1 | Write-Output
    foreach($name in @($web,$db)) {
        $owner=& docker inspect --format '{{ index .Config.Labels "mrhba.final01" }}' $name 2>$null
        if($owner -eq $tag){ & docker rm -f $name | Write-Output }
    }
    $owner=& docker volume inspect --format '{{ index .Labels "mrhba.final01" }}' $volume 2>$null
    if($owner -eq $tag){ & docker volume rm $volume | Write-Output }
    $owner=& docker network inspect --format '{{ index .Labels "mrhba.final01" }}' $network 2>$null
    if($owner -eq $tag){ & docker network rm $network | Write-Output }
    Write-Output "OWNED_QA_RESOURCES_CLEANED=$tag"
}
