import base64
import hashlib
import tempfile
import unittest
from pathlib import Path
from unittest.mock import MagicMock, Mock, patch

import requests

from video_worker import Worker


class S3OutputTests(unittest.TestCase):
    def test_references_and_frames_stay_on_authenticated_worker_route(self):
        worker = Worker.__new__(Worker)
        worker.state = {"job": {"id": "render-001"}}
        worker.comfy = "http://localhost:8188"
        worker.api = Mock(return_value=Mock(content=b"source bytes", headers={"Content-Type": "image/png"}))
        worker.s3 = Mock()
        with patch("video_worker.requests.post") as post:
            post.return_value.json.return_value = {"name": "source.png"}
            for frame in ("first", "last", "reference_0", "reference_3"):
                self.assertEqual(worker.upload_frame(frame), "source.png")
                worker.api.assert_called_with("GET", "/render-001/frames/" + frame)
                self.assertEqual(post.call_args.args[0], worker.comfy + "/upload/image")
                self.assertEqual(post.call_args.kwargs["files"]["image"][1], b"source bytes")
            worker.state["job"]["application"] = "dreamcover"
            worker.upload_frame("reference_0")
            self.assertEqual(post.call_args.kwargs["files"]["image"][0], "dreamcover_render-001_reference_0.png")
        self.assertEqual(worker.s3.mock_calls, [])

    def test_upload_and_resume_after_lost_acknowledgement(self):
        for engine, ext, mime in [("moss_edit", "png", "image/png"), ("fastvideo_h3", "mp4", "video/mp4")]:
            with self.subTest(engine=engine), tempfile.TemporaryDirectory() as directory, \
                    patch("video_worker.STATE", Path(directory)), patch("video_worker.requests.get") as get:
                worker = Worker.__new__(Worker)
                worker.state = {"job": {"id": "render-001", "engine": engine}, "status": "uploading"}
                worker.comfy = "http://localhost"
                worker.bucket, worker.folder = "bucket", "test/output files"
                worker.s3 = Mock()
                worker.heartbeat = Mock(return_value="uploading")
                worker.api = Mock(side_effect=[requests.Timeout(), MagicMock()])
                worker.save = Mock()
                get.return_value.__enter__.return_value.iter_content.return_value = [b"abc", b"def"]
                digest = hashlib.sha256(b"abcdef")
                with self.assertRaises(requests.Timeout):
                    worker.finish({"filename": "test." + ext})
                worker.run_job()
                worker.s3.put_object.assert_called_once()
                fields = worker.s3.put_object.call_args.kwargs
                self.assertEqual(fields["Bucket"], worker.bucket)
                self.assertEqual(fields["Key"], f"test/output files/{digest.hexdigest()}.{ext}")
                self.assertEqual(fields["ContentType"], mime)
                self.assertEqual(fields["ChecksumSHA256"], base64.b64encode(digest.digest()).decode())
                worker.api.assert_called_with("POST", "/render-001/complete",
                                              json={"transfer": "s3", "sha256": digest.hexdigest()})
                get.assert_called_once()
                self.assertFalse(list(Path(directory).iterdir()))
