"""Bind the supplied ComfyUI image API graphs without modifying their exports."""
import json
import math
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1] / "comfyui"
CATALOG = json.loads((ROOT / "images.json").read_text(encoding="utf-8"))
MODELS = CATALOG["models"]


def dimensions(model, job):
    params = job["parameters"]
    resolution = params["resolution"]
    ratio = params["aspect_ratio"]
    if resolution not in model["resolutions"]:
        raise ValueError("Unsupported image resolution")
    if ratio == "Source" and model["edit"]:
        w, h = job["source_size"]
    elif ratio in CATALOG["ratios"]:
        w, h = map(float, ratio.split(":"))
    else:
        raise ValueError("Unsupported aspect ratio")
    step = model["multiple"]
    aspect = min(4, max(0.25, w / h))
    if resolution.endswith("K"):
        edge = int(resolution[:-1]) * 1024
        short = round(edge / step * min(aspect, 1/aspect)) * step
        return (edge, short) if aspect >= 1 else (short, edge)
    budget = int(resolution.split()[0]) * 1024**2 // step**2
    # Balance relative aspect error and unused pixels, never exceed the budget.
    candidates = ((x, y) for x in range(1, math.ceil(math.sqrt(budget * aspect)) + 4)
                  for y in range(max(1, int(math.sqrt(budget / aspect)) - 4),
                                 min(budget // x, math.ceil(math.sqrt(budget / aspect)) + 4) + 1))
    a, b = min(candidates, key=lambda pair:
               2 * math.log(pair[0] / pair[1] / aspect)**2 + (1 - pair[0]*pair[1]/budget)**2)
    return a * step, b * step


def load(model):
    return json.loads((ROOT / model["workflow"]).read_text(encoding="utf-8"))


def build_image(job, references):
    model = MODELS[job["engine"]]
    if not (1 <= len(references) <= 4 if model["edit"] else not references):
        raise ValueError("Incorrect number of image references")
    graph = load(model)
    width, height = dimensions(model, job)
    size = {"width": width, "height": height}
    enhance = job["parameters"]["enhancer"] == "on"
    prompt, seed = job["prompt"], job["seed"]
    moss = job["engine"].startswith("moss")
    h3 = job["engine"].startswith("minimax_h3_image_")
    for index, filename in enumerate(references):
        node = str(100 + index)
        graph[node] = {"class_type": "LoadImage", "inputs": {"image": filename}}
        link = [node, 0]
        if index == 0:
            graph["110"] = {"class_type": "ImageScale", "inputs": {
                "image": link, "upscale_method": "lanczos", "crop": "center", **size}}
            link = ["110", 0]
        else:
            # Align auxiliary references without changing their framing.
            scale = str(110 + index)
            graph[scale] = {"class_type": "ImageScaleToTotalPixels", "inputs": {
                "image": link, "upscale_method": "lanczos", "megapixels": 1,
                "resolution_steps": model["multiple"]}}
            link = [scale, 0]
        if h3:
            # The H3 edit export uses one-based slots in both nodes.
            graph["32"]["inputs"][f"images.image_{index+1}"] = link
            graph["34"]["inputs"][f"images.image{index+1}"] = link
        elif moss:
            for encoder in ("36", "39"):
                graph[encoder]["inputs"][f"images.image_{index}"] = link
        else:
            graph["7"]["inputs"][f"images.image{index+1}"] = link
            graph["59"]["inputs"][f"images.image{index}"] = link

    if h3:
        if references:
            # Replace the example input, its fixed 16 MP scaler and comparison preview.
            for node in ("45", "48", "50", "56", "62"):
                del graph[node]
            graph["43"]["inputs"]["value"] = prompt
            graph["61"]["inputs"]["value"] = enhance
            graph["38"]["inputs"]["seed"] = seed
            graph["32"]["inputs"].update(size)
        else:
            del graph["14"]
            graph["23:24"]["inputs"]["value"] = prompt
            graph["23:22"]["inputs"]["switch"] = enhance
            graph["23:7"]["inputs"]["seed"] = seed
            graph["23:5"]["inputs"].update(size)
    elif not moss:
        graph["5"]["inputs"]["value"] = prompt
        graph["6"]["inputs"]["value"] = enhance
        graph["7"]["inputs"].update(seed=seed, **size)
        graph["11"]["inputs"]["noise_seed"] = seed
        graph["15"]["inputs"].update(size)
        if references:
            graph["61"]["inputs"]["reference"] = ["110", 0]
            for node in ("55", "60", "63"):
                del graph[node]
        else:
            del graph["16"]
            graph["17"]["inputs"].update(size)
    elif not references:
        del graph["19"]
        graph["18:17"]["inputs"]["value"] = prompt
        graph["18:16"]["inputs"]["switch"] = enhance
        graph["18:6"]["inputs"].update(size)
        graph["18:7"]["inputs"]["seed"] = seed
    else:
        for node in ("8", "20", "27", "29"):
            del graph[node]
        graph["28"]["inputs"].update(size)
        graph["37"]["inputs"]["seed"] = seed
        if enhance:
            rewrite = load(MODELS["moss_t2i"])["18:27"]
            rewrite["inputs"].update(clip=["33", 0], prompt=prompt, max_length=1024,
                system_prompt="Rewrite the request as a concise English image edit instruction. "
                              "Preserve image numbers and quoted text. Specify only requested changes "
                              "and keep unrelated details unchanged. Return only the instruction.")
            graph["120"] = rewrite
            prompt = ["120", 0]
        graph["39"]["inputs"]["prompt"] = prompt
    return graph
