# File operation storage tests

These Python 3 integration tests create and delete synthetic files on a disposable Nextcloud account. Give that account writable test directories backed by the storage providers you want to exercise. Supply the canonical Nextcloud URL and read the account's app password from a private file. The examples below use an installation at `https://nextcloud.example.test`.

## Rename, copy, move and delete

List the top-level test mount names in a JSON array, for example `["", "Local QA", "S3 QA", "SMB QA"]`. The empty string includes the account's home. Enable server execution and start the file-operation worker. The DAV cases send ordinary synchronous requests. The server cases submit to the Files OCS batch endpoint and wait for the worker result. A rename is a same-directory move.

```sh
python3 storage_matrix.py --base https://nextcloud.example.test --user qa \
  --password-file app-password.txt --mounts-json mounts.json \
  --full --archive --workers 2 --journal transfers.jsonl
python3 storage_matrix.py --base https://nextcloud.example.test --user qa \
  --mounts-json mounts.json --full --check-only --journal transfers.jsonl
```

For N mounts the full matrix has 4 × N² distinct cases. With 11 mounts it has 484. Each case checks rename, copy, move and delete in order, reading the expected bytes and checking that old paths disappear. Each directory includes nested directories, an empty directory, an empty file and a non-ASCII or escaped path. Archive verification compares all entry names and the bytes of every file. Without `--archive` the runner reads the expected files individually and issues a PROPFIND on the empty directory. To test a single pair, use `--mode server --pair 'Local QA' 'SMB QA' --tree` in place of `--full`.

The journal is bound to the server URL, account and test format. Each verified case is written when it finishes. Repeating the same command retries missing cases with new synthetic paths. Either a live run or a journal-only check exits unsuccessfully if the requested matrix is incomplete. If submission or polling loses the result, the journal contains the request ID, known batch ID and fixture paths. Check the batch before removing these retained test files. Use a fresh journal when changing the build or the storage behind a mount.

## Permanently delete selected trash entries

Enable the trash app. Run the transfer matrix first, then allow its deleted fixtures to age five minutes. Each mount needs at least two signed fixtures of each object type in the trash. The runner matches the original path, checks the marker and size of the test payload, deletes one fixture per transport and confirms that its individual trash entry returns 404.

```sh
python3 trash_storage_matrix.py --base https://nextcloud.example.test --user qa \
  --password-file app-password.txt --mounts-json mounts.json --journal trash.jsonl
python3 trash_storage_matrix.py --base https://nextcloud.example.test --user qa \
  --mounts-json mounts.json --check-only --journal trash.jsonl
```

The trash matrix has 4 × N cases. A storage provider or trash policy that produces no eligible entries leaves those cases visible in the summary and returns a failing exit status. These checks cover selected permanent deletes. Run separate tests for complete trash snapshots, public shares, operating-system clients, web UI selection, and switching between client and server execution. Document whether an external service is connected directly or through a second Nextcloud instance.
