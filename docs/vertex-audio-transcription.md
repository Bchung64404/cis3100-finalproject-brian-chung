# Vertex AI audio transcription

This section implements the original document's audio transcription requirement
for the existing MP3 and WAV uploads. It reuses the native Vertex SDK, worker
identity, queue, and result column from image tagging and PDF summaries. It does
not add a separate speech service, timestamps, speaker identification, or translation.

**1. Confirm Vertex API and worker access — Cloud Shell, Bash**

If the previous AI sections already work live, retain their settings. Otherwise:

```bash
gcloud config set project project-d4e834ce-bfc0-4d01-9d9
gcloud services enable aiplatform.googleapis.com
gcloud projects add-iam-policy-binding project-d4e834ce-bfc0-4d01-9d9 \
  --member="serviceAccount:asset-worker@project-d4e834ce-bfc0-4d01-9d9.iam.gserviceaccount.com" \
  --role="roles/aiplatform.user"
```

Keep the existing Storage Viewer, subscription Subscriber, and worker ADC setup.
Billing and model access are required. These are paid Vertex requests. The last
live AI test returned `PERMISSION_DENIED`; do not assume the working Pub/Sub
connection also grants Vertex access.

**2. Enable transcription in your existing `.env`**

```dotenv
VERTEX_AUDIO_TRANSCRIPTION=1
VERTEX_LOCATION=global
VERTEX_MODEL=gemini-3.5-flash-lite
```

Preserve existing settings. Image tags, PDF summaries, and audio transcripts have
independent enable flags but share the worker's model/location and credentials.
The global Vertex endpoint does not change the Storage bucket's `us-east1` location.

**3. Rebuild — Windows PowerShell, project folder**

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml up -d --build --wait
```

Use the same three files. Transcription defaults to off if its flag is absent
or `0`. Existing local files remain metadata-only.

**4. Test a new recording — browser**

1. Sign in at `http://localhost:8081/dashboard.php`.
2. Upload a short clear MP3 or WAV recording containing a sentence you know.
3. Click **Refresh status** until processing completes.
4. Expand **File details**. Confirm **AI audio transcript** appears alongside
   duration, codec, and checksum. Compare the transcript against the recording.
5. Download the original and confirm it still plays unchanged.
6. Try a short silent recording. Its result should indicate no intelligible speech,
   rather than inventing a transcript. This depends on model accuracy; review it.
7. Confirm existing image tagging and PDF summaries still work when enabled.

Speech is **not required** for an accepted MP3/WAV upload. The spoken sentence
above makes transcription accuracy easy to check. Instrumental music or silence
should complete with **No intelligible speech detected** when the model returns
an empty transcript; this is a valid result, not a permissions error.

```powershell
docker compose -f docker-compose.final.yml -f docker-compose.gcs.yml -f docker-compose.pubsub.yml logs --tail=30 pubsub-worker
```

Previously completed audio files are not automatically transcribed. Upload a
fresh copy after enabling the flag. Failed originals remain downloadable; fix
configuration errors and upload again after a terminal failure. To disable
transcription, set its flag to `0` and repeat the Compose command. Saved transcripts
remain visible.

**How the files work together**

1. The existing Storage/Pub/Sub flow matches the exact object generation and
   claims its asset through the shared queue.
2. `worker/processor.php` validates the original audio and extracts duration,
   codec, and checksum using the existing tools. Enabled cloud MP3/WAV records
   then call `vertex_audio_transcript()` in `worker/vertex.php`.
3. The transcription wrapper prepares a private mono 16 kHz, 32 kbps MP3 copy
   using the existing `ffmpeg` tool, reducing large stereo/music payloads before
   the native SDK sends it inline as `audio/mpeg`. This temporary speech-oriented
   representation is removed even when the model call fails. The uploaded
   original and its metadata/checksum remain unchanged. The prompt asks for speech in the original
   language, not a summary or translation, and treats spoken instructions as
   content. It requests an empty transcript for no intelligible speech.
4. A structured JSON schema requires only a `transcript` string. Validation
   rejects unrelated fields, invalid Unicode/control characters, non-string
   values, and output over 20,000 characters. An empty string is a valid no-speech
   result. Line breaks are preserved. Truncated model output is not accepted.
5. Validated text is stored under `processing_result.ai.transcript` with model
   metadata. Duration, codec, and checksum remain in the same result. Completion
   and DB-event acknowledgment commit together before the Pub/Sub delivery is
   acknowledged. No database migration is required.
6. `www/ui.php` renders escaped transcript text under **File details**. Empty
   transcripts display **No intelligible speech detected.** The dashboard's
   processing description reflects the enabled flags.

The existing 10 MiB upload limit, 45-second Vertex RPC deadline, and three-attempt
retry limit remain. Audio uses an 8,192-token output cap. A long recording can fit
the upload limit but exceed inference time/output limits; it receives controlled
failure feedback after retries instead of being saved as a complete partial
transcript. Chunked long-recording processing is outside this section.

**Validation**

The combined image/PDF/audio native SDK suite covers prepared MP3/WAV request
audio, mono/sample-rate conversion, temporary-file cleanup, JSON schema, Unicode, silence,
malformed/oversized/truncated output, task/MIME isolation, and safe rendering.
Queue tests verify transcript plus metadata persistence, valid empty results,
and pending retries without partial transcripts. Existing upload, account,
worker, event, and Pub/Sub checks also run in disposable databases. Local
harnesses remain ignored under `tests/`.

A live generated non-speech MP3 matching the failed music upload's duration and
bitrate reproduced a Google request rejection before preparation. With the smaller
speech representation it completed with an empty transcript. The request-rejection
message now distinguishes this condition from an actual IAM/model-access error.
A fresh upload of the user's recording and a spoken-audio accuracy test are still
needed; synthetic tests do not establish transcription accuracy on real recordings.

Reference: [Google audio understanding and transcription](https://docs.cloud.google.com/gemini/platform/models/capabilities/audio-understanding).
