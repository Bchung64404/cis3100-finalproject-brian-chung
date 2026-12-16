# Connect the local application to Google Cloud Storage

After completing this storage checklist, follow [the Pub/Sub worker checklist](pubsub-worker.md)
to enable cloud inspection. The two-file mode below remains useful for storage-only testing.

Follow these steps in order. Your bucket and Pub/Sub notification already work;
these steps give the application on your Windows computer access to the bucket.
If a command fails, resolve that error before moving to the next step.

**1. Set up permissions in Google Cloud Shell — Bash**

Open Google Cloud Console and click **Activate Cloud Shell** in the top toolbar.
Run:

```bash
gcloud config set project project-d4e834ce-bfc0-4d01-9d9
gcloud services enable iamcredentials.googleapis.com

gcloud iam service-accounts create asset-web \
  --display-name="Smart Asset Web"
```

If the last command says the service account already exists, continue. Otherwise,
it should create the account. Then run these two permission commands:

```bash
gcloud storage buckets add-iam-policy-binding \
  gs://project-d4e834ce-bfc0-4d01-9d9-smart-assets \
  --member="serviceAccount:asset-web@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com" \
  --role="roles/storage.objectUser"

gcloud iam service-accounts add-iam-policy-binding \
  asset-web@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com \
  --member="user:$(gcloud config get-value account)" \
  --role="roles/iam.serviceAccountTokenCreator"
```

The first lets the application manage files in your bucket. The second lets your
Google user sign in locally as the application's service account. No JSON
service-account key download is needed. Use this same Google user in step 3.

**2. Install Google Cloud CLI on Windows**

On your Windows computer, install the
[Google Cloud CLI](https://docs.cloud.google.com/sdk/docs/install).
Skip installation if you already have it.

Open a **new PowerShell terminal**, then check:

```powershell
gcloud --version
```

Expected: version information. If PowerShell says `gcloud` is not recognized,
finish installation and reopen the terminal before continuing.

**3. Sign in on Windows — PowerShell**

Run these commands in your Windows PowerShell terminal, not Cloud Shell:

```powershell
gcloud auth login
gcloud config set project project-d4e834ce-bfc0-4d01-9d9
gcloud auth application-default login --impersonate-service-account=asset-web@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com
```

Complete the browser sign-in prompts with the Google user from step 1. Then run:

```powershell
$assetAdcPath = Join-Path $env:APPDATA 'gcloud/application_default_credentials.json'
Test-Path -LiteralPath $assetAdcPath
$assetAdcPath.Replace('\', '/')
```

Expected: `True`, followed by a file path. Copy that **path** for step 4.
If you use a custom `CLOUDSDK_CONFIG`, use its ADC file path instead. Do not share
or copy the credential file's contents into the project.

**4. Update your project's `.env` file**

Keep your existing database and email settings. Add or update these three lines:

```dotenv
GOOGLE_CLOUD_PROJECT=project-d4e834ce-bfc0-4d01-9d9
GCS_BUCKET=project-d4e834ce-bfc0-4d01-9d9-smart-assets
GOOGLE_ADC_FILE=C:/Users/Bchun/AppData/Roaming/gcloud/application_default_credentials.json
```

For `GOOGLE_ADC_FILE`, use the actual path printed in step 3 if it differs from
the example. Save `.env`. This file and the credentials must stay out of Git.

**5. Start the cloud-enabled application — PowerShell**

Start Docker Desktop. In your Windows terminal, go to the project folder:

```powershell
Set-Location 'C:\Users\Bchun\Downloads\cis3100-lab04-brian-chung'
```

Migration 005 and a database backup were already completed during implementation
on this workspace. If you are using a different existing installation, back up
its database and upload volume before upgrading. The migration command below is
safe to repeat:

```powershell
docker compose -f docker-compose.final.yml run --rm migrate
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml up -d --build --wait
```

Use **both Compose files** whenever you want cloud uploads. The second file
enables cloud mode and mounts your credential file read-only.

**6. Run the connection test — PowerShell**

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml exec php-app php /var/www/scripts/check-gcs.php --write-test
```

Expected: `PASS` messages for authenticated access, upload/download, and cleanup.
This creates a small temporary test object in your real bucket and deletes it.
If this fails, resolve it before testing dashboard uploads.

**7. Test the dashboard — browser**

Open **http://localhost:8081/dashboard.php** and:

1. Sign in and upload a small PNG, PDF, or WAV.
2. In Google Cloud Console, open **Cloud Storage → Buckets →
   project-d4e834ce-bfc0-4d01-9d9-smart-assets → Objects**. Confirm a new file
   appears under `assets/`. Its random name is expected.
3. Download that file through the dashboard and check that it opens correctly.
4. Download an older local upload too.
5. Sign in with your second account. The first account's files should not appear.

Cloud files staying **Queued** is expected. Automatic cloud processing will be
added in the next section when the worker is connected to Pub/Sub.

**8. Check the upload notification — Cloud Shell, Bash**

```bash
gcloud pubsub subscriptions pull asset-uploaded-review \
  --project=project-d4e834ce-bfc0-4d01-9d9 \
  --limit=10 \
  --auto-ack \
  --format=json
```

Find an `OBJECT_FINALIZE` message with an `objectId` matching your dashboard
upload. Other test notifications may also appear. If empty, wait briefly and
repeat the pull command. Pulling a notification does not process the asset.

When steps 6–8 pass, the live storage checks for this section are complete.

To switch new uploads back to local storage, run in PowerShell:

```powershell
docker compose -f docker-compose.final.yml up -d --build --wait
```

This removes the cloud credential mount. Existing cloud downloads will require
you to start with both Compose files again; local downloads remain available.

For explanations of the file interactions and completed automated tests, see
[Cloud Storage implementation details](cloud-storage-design.md).
