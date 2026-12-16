param([Parameter(Mandatory = $true)][string]$ImageTag)
$ErrorActionPreference = 'Stop'
if ($ImageTag -notmatch '^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$') { throw 'Invalid image tag.' }
$gcloud = if (Get-Command gcloud.cmd -ErrorAction SilentlyContinue) { 'gcloud.cmd' } else { 'gcloud' }
function G { & $gcloud @args; if ($LASTEXITCODE -ne 0) { throw 'Google Cloud deployment command failed.' } }
$repo = Split-Path -Parent $PSScriptRoot
$project = 'project-d4e834ce-bfc0-4d01-9d9'
$region = 'us-east1'
$sql = $project + ':' + $region + ':smart-asset-postgres'
$registry = $region + '-docker.pkg.dev/' + $project + '/smart-asset-images/'
$webImage = $registry + 'smart-asset-web:' + $ImageTag
$workerImage = $registry + 'smart-asset-worker:' + $ImageTag
$webIdentity = 'asset-web@' + $project + '.iam.gserviceaccount.com'
$workerIdentity = 'asset-worker@' + $project + '.iam.gserviceaccount.com'
$migrationIdentity = 'asset-migrator@' + $project + '.iam.gserviceaccount.com'
$pushIdentity = 'asset-push-invoker@' + $project + '.iam.gserviceaccount.com'

G run jobs deploy smart-asset-migrate --project $project --region $region --image $webImage `
    --service-account $migrationIdentity --set-cloudsql-instances $sql `
    --env-vars-file (Join-Path $repo 'deployment/cloudrun-migrate.env.yaml') `
    --set-secrets 'PGPASSWORD=smart-asset-migration-db-password:1,PGWORKER_PASSWORD=smart-asset-worker-db-password:1' `
    --command php --args /var/www/scripts/migrate.php --tasks 1 --parallelism 1 --max-retries 0 --task-timeout 180s --cpu 1 --memory 512Mi --quiet
G run jobs execute smart-asset-migrate --project $project --region $region --wait --quiet

G run deploy smart-asset-worker --project $project --region $region --image $workerImage `
    --service-account $workerIdentity --add-cloudsql-instances $sql `
    --env-vars-file (Join-Path $repo 'deployment/cloudrun-worker.env.yaml') `
    --set-secrets 'PGPASSWORD=smart-asset-worker-db-password:1' `
    --port 8080 --cpu 1 --memory 512Mi --timeout 300s --concurrency 1 --min-instances 0 --max-instances 2 --no-allow-unauthenticated --quiet
$workerUrl = (G run services describe smart-asset-worker --project $project --region $region --format 'value(status.url)').Trim()
G run services add-iam-policy-binding smart-asset-worker --project $project --region $region `
    --member ('serviceAccount:' + $pushIdentity) --role roles/run.invoker --quiet
$subscription = G pubsub subscriptions list --project $project --filter ('name=projects/' + $project + '/subscriptions/asset-processing-cloud') --format 'value(name)'
if (![string]::IsNullOrWhiteSpace([string]$subscription)) {
    G pubsub subscriptions modify-push-config asset-processing-cloud --project $project --push-endpoint ($workerUrl + '/') `
        --push-auth-service-account $pushIdentity --push-auth-token-audience $workerUrl --quiet
} else {
    G pubsub subscriptions create asset-processing-cloud --project $project --topic asset-uploaded-cloud `
        --push-endpoint ($workerUrl + '/') --push-auth-service-account $pushIdentity --push-auth-token-audience $workerUrl `
        --ack-deadline 300 --min-retry-delay 10s --max-retry-delay 60s --quiet
}

G run deploy smart-asset-web --project $project --region $region --image $webImage `
    --service-account $webIdentity --add-cloudsql-instances $sql `
    --env-vars-file (Join-Path $repo 'deployment/cloudrun-web.env.yaml') `
    --set-secrets 'PGPASSWORD=smart-asset-app-db-password:1,SMTP_USER=smart-asset-smtp-user:1,SMTP_PASSWORD=smart-asset-smtp-password:1' `
    --port 8080 --cpu 1 --memory 512Mi --timeout 90s --concurrency 2 --min-instances 0 --max-instances 2 --allow-unauthenticated --quiet
$webUrl = (G run services describe smart-asset-web --project $project --region $region --format 'value(status.url)').Trim()
G run services update smart-asset-web --project $project --region $region --update-env-vars ('APP_URL=' + $webUrl + ',APP_RELEASE=' + $ImageTag) --quiet
Write-Output ('Web application: ' + $webUrl)
Write-Output ('Authenticated worker: ' + $workerUrl)
