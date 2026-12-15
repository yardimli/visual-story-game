import unittest

from image_workflow import CATALOG, MODELS, build_image, dimensions
from video_worker import output_video


class ImageWorkflowTests(unittest.TestCase):
    def test_graphs(self):
        for engine, model in MODELS.items():
            for count in ([1, 2, 3, 4] if model["edit"] else [0]):
                for enhancer in ("on", "off"):
                    job = {"engine": engine, "prompt": "New prompt", "seed": 17,
                           "parameters": {"resolution": model["resolutions"][1], "aspect_ratio": "9:16", "enhancer": enhancer}}
                    refs = [f"{i}.png" for i in range(count)]
                    graph = build_image(job, refs)
                    for node in graph.values():
                        for value in node["inputs"].values():
                            if isinstance(value, list):
                                self.assertIn(value[0], graph)
                    self.assertEqual(refs, [n["inputs"]["image"] for n in graph.values()
                                            if n["class_type"] == "LoadImage"])
                    self.assertEqual(graph[model["outputNode"]]["class_type"], "SaveImage")
                    if engine.startswith("minimax_h3_image_"):
                        cond = graph["32" if count else "23:5"]["inputs"]
                        self.assertEqual((cond["width"], cond["height"]), (1152, 2048))
                        self.assertEqual(graph["38" if count else "23:7"]["inputs"]["seed"], 17)
                        self.assertEqual(graph["43" if count else "23:24"]["inputs"]["value"], "New prompt")
                        switch = graph["61"]["inputs"]["value"] if count else graph["23:22"]["inputs"]["switch"]
                        self.assertEqual(enhancer == "on", switch)
                        for i in range(1, count + 1):
                            self.assertEqual(cond[f"images.image_{i}"], [str(109+i), 0])
                            self.assertEqual(cond[f"images.image_{i}"], graph["34"]["inputs"][f"images.image{i}"])
                    elif engine.startswith("ideogram"):
                        self.assertEqual(enhancer == "on", graph["6"]["inputs"]["value"])
                        for i in range(count):
                            self.assertEqual(graph["59"]["inputs"][f"images.image{i}"],
                                             graph["7"]["inputs"][f"images.image{i+1}"])
                    elif count:
                        self.assertEqual(enhancer == "on", "120" in graph)
                        for i in range(count):
                            self.assertEqual(graph["36"]["inputs"][f"images.image_{i}"],
                                             graph["39"]["inputs"][f"images.image_{i}"])
                    else:
                        self.assertEqual(enhancer == "on", graph["18:16"]["inputs"]["switch"])

    def test_sizes(self):
        for model in MODELS.values():
            for resolution in model["resolutions"]:
                for ratio in CATALOG["ratios"] + (["Source"] if model["edit"] else []):
                    job = {"source_size": [1920, 1080],
                           "parameters": {"aspect_ratio": ratio, "resolution": resolution}}
                    w, h = dimensions(model, job)
                    a, b = job["source_size"] if ratio == "Source" else map(float, ratio.split(":"))
                    self.assertLess(abs((w/h)/(a/b) - 1), 0.04)
                    self.assertEqual(w % model["multiple"], 0)
                    self.assertEqual(h % model["multiple"], 0)
                    if resolution.endswith("K"):
                        self.assertEqual(max(w, h), int(resolution[0]) * 1024)
                    else:
                        self.assertLessEqual(w*h, int(resolution[0])*1024**2)

    def test_png(self):
        item = {"filename": "output.png", "type": "output"}
        self.assertEqual(output_video({"outputs": {"9": {"images": [item]}}}, "9", ".png"), item)
