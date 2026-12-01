import hashlib
import json
import re
import sys
from pathlib import Path

import pymupdf
from fontTools.pens.boundsPen import BoundsPen
from fontTools.ttLib import TTFont

output = Path(sys.argv[1])
fonts = Path(__file__).resolve().parents[3] / "packages/design/fonts"
pdfs = {path.stem: pymupdf.open(path) for path in output.glob("*.pdf")}


def source_bounds(character, weight):
    with TTFont(fonts / f"NotoSansCJKsc-{weight}.otf") as font:
        glyphs = font.getGlyphSet()
        pen = BoundsPen(glyphs)
        glyphs[font.getBestCmap()[ord(character)]].draw(pen)
        x0, y0, x1, y1 = pen.bounds
        return x0, -y1, x1, -y0


def printed_bounds(page, character):
    for span in page.get_texttrace():
        for codepoint, glyph, *_ in span["chars"]:
            if codepoint == ord(character):
                font = int(re.fullmatch(r"Type3 \((\d+) 0 R\)", span["font"])[1])
                doc = page.parent
                encoding = doc.xref_get_key(font, "Encoding/Differences")[1]
                name = re.findall(r"/[a-zA-Z0-9]+", encoding)[glyph]
                streams = doc.xref_get_key(font, "CharProcs")[1]
                stream = int(re.search(rf"{name}\s+(\d+)\s+0\s+R", streams)[1])
                return tuple(map(float, doc.xref_stream(stream).splitlines()[0].split()[2:6]))
    raise AssertionError(f"Missing glyph {character}")


def report_metrics(doc):
    assert len(doc) > 1
    rows = []
    for index, page in enumerate(doc, 1):
        assert abs(page.rect.width - 595.28) < 1
        assert abs(page.rect.height - 841.89) < 1
        lines = page.get_text().splitlines()
        assert lines.pop(0) == f"第 {index} 页 / 共 {len(doc)} 页"
        if index == 1:
            assert lines.pop(0) == "端午节敬仪专用收费表"
        assert lines[:3] == ["姓名", "支票号码", "金额"]
        assert lines.pop() == "演示数据 · SAMPLE"
        rows.extend(lines[3:])

    expected = [line for index in range(1, 121)
                for line in (f"虚构成员{index:03}", f"{index:06}", "123.45")]
    assert rows == expected

    outlines = {}
    for character, weight, other in [("端", "Bold", "Regular"), ("虚", "Regular", "Bold")]:
        actual = printed_bounds(doc[0], character)
        matched = source_bounds(character, weight)
        alternate = source_bounds(character, other)
        assert actual == matched and actual != alternate
        outlines[character] = {"weight": weight, "printed": actual, "source": matched, "alternate": alternate}

    return {
        "pages": len(doc), "exact_rows": len(rows) // 3,
        "repeated_headers": True, "correct_page_counters": True, "demo_watermark_each_page": True,
        "type3_glyph_bounds": outlines, "producer": doc.metadata["producer"],
    }


def raster(page):
    return page.get_pixmap(dpi=100, colorspace=pymupdf.csRGB, alpha=False)


def raster_difference(original, imported):
    assert original.rect == imported.rect
    assert original.get_text() == imported.get_text()
    before, after = raster(original), raster(imported)
    assert (before.width, before.height) == (after.width, after.height)
    a, b = before.samples, after.samples
    changed = sum(a[i:i + 3] != b[i:i + 3] for i in range(0, len(a), 3)) if a != b else 0
    total = before.width * before.height
    assert changed / total <= 0.001
    return {"changed_pixels": changed, "pixels": total,
            "difference_percent": 100 * changed / total, "exact_text": True}


metrics = {"pymupdf": pymupdf.__version__, "dpi": 100, "smoke_a": {}, "smoke_b": {}}
for name, doc in sorted(pdfs.items()):
    (output / f"{name}.txt").write_text("\f\n".join(page.get_text() for page in doc), encoding="utf-8")
    for page in doc:
        raster(page).save(output / f"{name}-{page.number + 1}.png")

for name in ("check-collect", "service-desk"):
    metrics["smoke_a"][name] = report_metrics(pdfs[name])

assert "SAMPLE" not in pdfs["no-watermark"][0].get_text()
assert "Page 1 / 1" in pdfs["no-watermark"][0].get_text()
reviewed, signed, certificate = (pdfs[name] for name in ("service-desk", "signed-derivative", "certificate"))
assert len(signed) == len(reviewed) + len(certificate) == len(reviewed) + 1
metrics["smoke_b"]["reviewed_pages"] = [raster_difference(page, signed[page.number]) for page in reviewed]
metrics["smoke_b"]["certificate"] = raster_difference(certificate[0], signed[-1])
reviewed_hash = hashlib.sha256((output / "service-desk.pdf").read_bytes()).hexdigest()
assert "签名证书" in signed[-1].get_text() and reviewed_hash in signed[-1].get_text()

result = json.dumps(metrics, ensure_ascii=False, indent=2) + "\n"
(output / "metrics.json").write_text(result, encoding="utf-8")
print(result, end="")
