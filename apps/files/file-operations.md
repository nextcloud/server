# File operations in Files

## Choosing how operations run

The Files administration settings control whether supported actions execute through the client or through a background worker. This setting applies to the whole instance. Administrators can separately choose the default activity display and click behaviour. Users can override those display and click preferences in Files settings. Changing an instance default preserves personal choices. Applying a default to everyone requires confirmation and resets the personal choice for that setting.

| Action | Server execution | Client execution |
| --- | --- | --- |
| Rename, move, copy and delete files or folders | Files submits entries, receives a batch receipt and refreshes the affected folders when results arrive. | Files schedules each entry in the current page. Signed-in clients can request a synchronous result with an inverse receipt. Ordinary DAV clients continue to receive the outcome of the DAV request. |
| Delete individual entries from trash | The worker checks the identity of the selected trash entry before permanent deletion. | Files uses the existing trash service. |
| Empty trash | Submission records the entries present at confirmation. Later arrivals stay in trash. | Files uses the existing empty-trash action. |
| Upload files, archives and directory trees | The uploading device provides the bytes. The browser records discovered children and upload progress. | The same upload path applies. |

During a chunked upload, Files tracks each file separately. If a chunk still fails after retries, the browser stops sending that file's remaining chunks and waits for its in-flight requests to finish. Other files in the batch can continue. If the browser loses the response while creating the temporary directory or during final assembly, temporary chunks can remain on the server. The DAV background job `UploadCleanup` removes abandoned upload directories once the directory and its chunks are older than `cache_chunk_gc_ttl` (24 hours by default).

Use F2 to rename a selected entry. In the authenticated file list, Ctrl+C or Ctrl+X captures selected entries and Ctrl+V submits the operation in the current destination. Cut and paste rechecks the source identity. Text fields keep native clipboard handling. The activity button in the Files toolbar opens the beta display. Its filters show all activity, active work or entries that need attention. Individual operations can be expanded. Refreshing Files restores server activity. Browser uploads and synchronous operations belong to the current page.

## Activity controls

The activity panel shows an icon for the action and an outline around active batches. Expand a batch to see the source and destination of each item. A blue outline means queued, yellow means running, green means completed and red means an error or conflict. The status is also available to assistive technology. Large batches load one page of items at a time.

Users can open the Active tab automatically when work begins. The panel closes when the work finishes unless the user interacts with it. Administrators can set the instance default and reset individual overrides. The deletion warning has its own preference. Permanent deletion still requires confirmation. When the trash app is unavailable, the warning is mandatory.

Use Undo and Redo on a batch or individual item. In Files, Ctrl+Z and Ctrl+Shift+Z invoke those actions. The server checks the current user, file identity, destination and the receipt for the original action before changing anything. Changes since the original action, a missing receipt or an occupied destination can prevent reversal. Permanent deletion cannot be undone. Retry submits eligible failed entries and keeps successful entries intact.

Removing a batch from history stops its pending entries. A file operation already under way can finish. Clearing history applies this to the current account. An opted-in native client may still need a small technical receipt to reconcile an interrupted request.

## Workers, history and permissions

The queue uses the configured Nextcloud database and background jobs. For low-latency execution, run a supervised `occ background-job:worker` with the Files wake and queue job classes. Keep the instance's normal background job service running. The worker claims entries and records individual outcomes. A partially successful batch can contain completed, failed, conflicting or skipped entries.

The authenticated user's file view and the external mount's authentication mechanism determine which resources the worker can reach. Session-only credentials require synchronous execution. Public links use their own share scope and current permissions. Other viewers can see that an accessible object is busy. Batch details are scoped to the requester. The web activity feed can show active work and up to 50 recent completed batches from the preceding 24 hours. Background cleanup prunes expired terminal batches and entries. Direct clients use their receipts to reconcile an interrupted response.

## DAV clients

Ordinary DAV callers keep synchronous MOVE, COPY and DELETE. A participating client asks the authenticated Files DAV route for capabilities using OPTIONS and `X-NC-Operation-Queue: 1`. It must check the version and execution mode before opting in. The opted-in client persists its request identity, accepts a receipt, and waits for the terminal result before updating local sync state. A network timeout gives no proof of success or failure. Windows clients that support guarded replay also negotiate the dedicated replay method in OPTIONS. A server that does not advertise this extension cannot handle a guarded replay.

Uploads and trash use their respective DAV or application routes. Generic WebDAV mounts in Windows Explorer and the Nextcloud Desktop synchronization application are distinct clients. Each requires its own compatibility checks.

An Android client can request compact receipts for OCS trash operations by sending both `X-NC-Operation-Queue: 1` and `X-NC-Operation-Client: android` on its receipt lookup and submission. An authenticated GET to `operation-batches/client-request/{uuid}` advertises `X-NC-Operation-Receipt: compact-v1` even when that UUID has no recorded operation yet. The receipt stays keyed by the original owner and UUID across upgrades. The server keeps entry ordinals, outcomes and errors for recovery. Once the batch completes, the worker removes the entry paths and reservations and the batch leaves the web activity feed. Clients can retain their own display labels. Unmarked OCS submissions keep the existing web history behavior.

An updated client can opt in to shared web and mobile history by sending `X-NC-Operation-History: full` with its negotiated operation. For large operations, `compact=1` on a status request returns counts without the list of files. Read children from `operation-batches/{id}/entries` in ascending ordinal order. Pass the previous response’s `nextAfter` as `after` until the server returns null.

## External storage

File operations use the existing storage adapters. Read-only mounts, renamed source paths and conflicting destinations can produce individual failures. On SFTP, a replacement is prepared before publication. On Swift, a populated destination directory is rejected before overwriting children. A manifest copy references the source manifest's segment objects. Nextcloud coordinates its own reservations. Applications writing directly to an unversioned object store can change a key between a metadata check and deletion.

See the [integration matrix instructions](tests/integration/storage_matrix.md) to reproduce checks against your own disposable accounts and external mounts.
