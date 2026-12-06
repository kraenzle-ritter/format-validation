#!/usr/bin/env python3
"""Make the PDF fixtures from text of our own, so no holding's scan is in the package.

- correct.pdf: a two-page "scan" (CCITT G4 images) with an OCR text layer
  (ocrmypdf), as archives get them from scanning services.
- jbig2.pdf: one page whose image is coded as JBIG2: an immediate generic
  region with MMR, the coding of CCITT G4, as no JBIG2 encoder is at hand.
  MuPDF renders it right; poppler (25.03) draws a stray vertical line from
  one row down, without an error. Only for telling JBIG2 images apart.
- corrupted-pdf.pdf: correct.pdf whose page tree cannot be found and whose
  cross-reference table is damaged; qpdf gives up on it.
- attached.pdf: correct.pdf with an XML file attached and its first page
  turned by 90 degrees (embedded files, rotated and landscape pages).
- last_page_corrupted.pdf: two pages of CCITT G4 images; the second image's
  data is damaged, so it renders only partly (pdftocairo reports CCITTFax).

Needs ImageMagick, ocrmypdf with tesseract (deu), img2pdf, pikepdf, Pillow.
Run from this folder: python3 make-pdfs.py
"""

import io
import os
import struct
import subprocess
import tempfile

import pikepdf
from PIL import Image

PAGES = [
    "Protokoll der Sitzung vom 3. März 1912\n\nAnwesend: Herr Müller, Frau Grünig,\nHerr Keller (Aktuar).\n\n1. Das Protokoll der letzten Sitzung\nwird verlesen und genehmigt.",
    "2. Die Rechnung des Jahres 1911 schliesst\nmit einem Vorschlag von Fr. 312.40.\n\n3. Verschiedenes: keine Wortmeldungen.\n\nDer Präsident:          Der Aktuar:",
]


def page_image(text: str, path: str) -> None:
    """A bilevel slip at 300 dpi, 148 × 85 mm, the text set as on a typewriter."""
    subprocess.run([
        'magick', '-size', '1744x1000', 'xc:white', '-font', 'DejaVu-Sans-Mono', '-pointsize', '42',
        '-fill', 'black', '-annotate', '+120+140', text,
        '-threshold', '50%', '-type', 'bilevel', '-units', 'PixelsPerInch', '-density', '300',
        '-compress', 'Group4', path,
    ], check=True)


def g4_data(bitmap: Image.Image) -> bytes:
    """The CCITT G4 data of a bilevel image, one strip, as libtiff writes it."""
    buffer = io.BytesIO()
    bitmap.save(buffer, format='TIFF', compression='group4', tiffinfo={278: bitmap.height})
    tiff = Image.open(io.BytesIO(buffer.getvalue()))
    offset, length = tiff.tag_v2[273][0], tiff.tag_v2[279][0]
    return buffer.getvalue()[offset:offset + length]


def jbig2_stream(bitmap: Image.Image) -> bytes:
    """An embedded JBIG2 stream: page information, then one immediate lossless
    generic region coded with MMR (T.6), whose data is the G4 data."""
    width, height = bitmap.size
    # JBIG2 and G4 both take 1 as black; PIL's mode 1 takes 1 as white.
    data = g4_data(Image.eval(bitmap, lambda value: 255 - value).convert('1'))

    def segment(number: int, kind: int, page: int, body: bytes) -> bytes:
        # number, flags (type), referred-to segments (none), page association, length
        return struct.pack('>IBBBI', number, kind, 0, page, len(body)) + body

    page_info = struct.pack('>IIIIBH', width, height, 0, 0, 0, 0)
    region = struct.pack('>IIIIB', width, height, 0, 0, 0) + bytes([0x01]) + data
    return segment(0, 48, 1, page_info) + segment(1, 38, 1, region)


def strip_metadata(pdf: pikepdf.Pdf, title: str) -> None:
    pdf.docinfo = pdf.make_indirect(pikepdf.Dictionary(Title=pikepdf.String(title)))
    if pikepdf.Name.Metadata in pdf.Root:
        del pdf.Root.Metadata


def correct_pdf(work: str) -> None:
    images = []
    for number, text in enumerate(PAGES, 1):
        path = os.path.join(work, f'page{number}.tif')
        page_image(text, path)
        images.append(path)
    scan = os.path.join(work, 'scan.pdf')
    subprocess.run(['img2pdf', '--output', scan, *images], check=True)
    ocr = os.path.join(work, 'ocr.pdf')
    subprocess.run(['ocrmypdf', '--quiet', '-l', 'deu', '--output-type', 'pdf', '--optimize', '0', scan, ocr], check=True)
    with pikepdf.open(ocr) as pdf:
        strip_metadata(pdf, 'Protokoll 1912 (test fixture)')
        pdf.save('correct.pdf', deterministic_id=True)


def jbig2_pdf(work: str) -> None:
    path = os.path.join(work, 'slip.tif')
    page_image(PAGES[0], path)
    bitmap = Image.open(path).convert('1')
    width, height = bitmap.size
    pdf = pikepdf.new()
    image = pikepdf.Stream(pdf, jbig2_stream(bitmap))
    image.Type = pikepdf.Name.XObject
    image.Subtype = pikepdf.Name.Image
    image.Width, image.Height = width, height
    image.BitsPerComponent = 1
    image.ColorSpace = pikepdf.Name.DeviceGray
    image.Filter = pikepdf.Name.JBIG2Decode
    page = pdf.add_blank_page(page_size=(width * 72 / 300, height * 72 / 300))
    page.Resources = pikepdf.Dictionary(XObject=pikepdf.Dictionary(Im0=image))
    page.Contents = pdf.make_stream(f'q {width * 72 / 300} 0 0 {height * 72 / 300} 0 0 cm /Im0 Do Q'.encode())
    strip_metadata(pdf, 'JBIG2 slip (test fixture)')
    pdf.save('jbig2.pdf', deterministic_id=True)


def corrupted_pdf(work: str) -> None:
    plain = os.path.join(work, 'plain.pdf')
    with pikepdf.open('correct.pdf') as pdf:
        pdf.save(plain, object_stream_mode=pikepdf.ObjectStreamMode.disable, compress_streams=False, deterministic_id=True)
    data = bytearray(open(plain, 'rb').read())
    data = data.replace(b'/Type /Pages', b'/Type /Pagez').replace(b'/Type/Pages', b'/Type/Pagez')
    data = data.replace(b'/Pages ', b'/Pagez ')
    xref = data.rfind(b'xref')
    if xref > 0:
        data[xref:xref + 60] = b'x' * 60
    open('corrupted-pdf.pdf', 'wb').write(bytes(data))


def attached_pdf() -> None:
    with pikepdf.open('correct.pdf') as pdf:
        pdf.attachments['data.xml'] = pikepdf.AttachedFileSpec(pdf, b'<a/>\n', mime_type='text/xml')
        pdf.pages[0].Rotate = 90
        strip_metadata(pdf, 'Protokoll 1912 with an attachment (test fixture)')
        pdf.save('attached.pdf', deterministic_id=True)


def last_page_corrupted_pdf(work: str) -> None:
    images = []
    for number, text in enumerate(PAGES, 1):
        path = os.path.join(work, f'fax{number}.tif')
        page_image(text, path)
        images.append(path)
    fax = os.path.join(work, 'fax.pdf')
    subprocess.run(['img2pdf', '--output', fax, *images], check=True)
    with pikepdf.open(fax) as pdf:
        image = list(pdf.pages[1].images.values())[0]
        raw = bytearray(image.read_raw_bytes())
        middle = len(raw) // 2
        raw[middle:middle + 400] = bytes((byte ^ 0x5A) for byte in raw[middle:middle + 400])
        image.write(bytes(raw), filter=pikepdf.Name.CCITTFaxDecode, decode_parms=image.DecodeParms)
        strip_metadata(pdf, 'Fax 1912 (test fixture)')
        pdf.save('last_page_corrupted.pdf', deterministic_id=True)


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as work:
        correct_pdf(work)
        jbig2_pdf(work)
        corrupted_pdf(work)
        attached_pdf()
        last_page_corrupted_pdf(work)
