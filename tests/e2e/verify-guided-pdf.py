import hashlib
import json
import sys
import unicodedata
from pathlib import Path

import pymupdf

directory, prefix, language = sys.argv[1:]
directory = Path(directory)
reviewed = directory / f"{prefix}-reviewed_pdf.pdf"
signed = directory / f"{prefix}-signed_pdf.pdf"
certificate = json.loads((directory / f"{prefix}-certificate.json").read_bytes())
ink = (directory / f"{prefix}-signature.png").read_bytes()
assert hashlib.sha256(reviewed.read_bytes()).hexdigest() == certificate["sha256"]
assert hashlib.sha256(ink).hexdigest() == certificate["signature_sha256"]

with pymupdf.open(reviewed) as before, pymupdf.open(signed) as after:
    assert len(after) == len(before) + 1
    metrics = []
    for page_number, source in enumerate(before):
        imported = after[page_number]
        assert imported.rect == source.rect
        assert (abs(source.rect.width - 595.28) < 1 and abs(source.rect.height - 841.89) < 1)
        assert imported.get_text() == source.get_text()
        original_raster = source.get_pixmap(dpi=100, colorspace=pymupdf.csRGB, alpha=False)
        derivative_raster = imported.get_pixmap(dpi=100, colorspace=pymupdf.csRGB, alpha=False)
        original = original_raster.samples
        derivative = derivative_raster.samples
        pixels = original_raster.width * original_raster.height
        assert len(original) == len(derivative) == pixels * 3
        difference = 0 if original == derivative else sum(
            original[index:index + 3] != derivative[index:index + 3]
            for index in range(0, len(original), 3)
        )
        assert difference / pixels < 0.001
        metrics.append({"page": page_number + 1, "pixels": pixels, "changed_pixels": difference,
                        "difference_percent": difference * 100 / pixels, "exact_text": True})
    agreement_text = unicodedata.normalize("NFKC", "".join(page.get_text() for page in before))
    expected_title = "登记协议" if language == "zh-CN" else "Registration agreement"
    assert expected_title in agreement_text, agreement_text
    assert "示例访客林安" in agreement_text and "SAMPLE" in agreement_text
    certificate_text = unicodedata.normalize("NFKC", after[-1].get_text())
    assert ("签名证书" if language == "zh-CN" else "Signature certificate") in certificate_text
    assert certificate["document_public_id"] in certificate_text
    assert certificate["sha256"] in "".join(certificate_text.split())
    assert after[-1].get_image_info()

(directory / f"{prefix}-pdf-metrics.json").write_text(
    json.dumps({"dpi": 100, "language": language, "reviewed_pages": metrics}, indent=2) + "\n",
    encoding="utf-8",
)
