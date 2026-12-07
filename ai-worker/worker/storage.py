"""Reads asset bytes from the local shared volume or from GCS (ENV_MODE)."""
from __future__ import annotations

import os

from .config import Settings


class StorageReader:
    def __init__(self, settings: Settings):
        self.s = settings
        self._gcs = None

    def read(self, bucket: str, object_path: str) -> bytes:
        if ".." in object_path:
            raise ValueError("invalid object path")

        if bucket == "local" or not self.s.is_gcp:
            path = os.path.join(self.s.local_storage_root, object_path.lstrip("/"))
            with open(path, "rb") as fh:
                return fh.read(self.s.max_bytes + 1)

        if self._gcs is None:
            from google.cloud import storage  # lazy import

            self._gcs = storage.Client(project=self.s.project)
        blob = self._gcs.bucket(bucket).blob(object_path)
        return blob.download_as_bytes()
