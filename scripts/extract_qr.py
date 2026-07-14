import sys
import os
import re
try:
    import fitz
    from pyzbar.pyzbar import decode
    from PIL import Image
    import io
except ImportError as e:
    print(f"Error: {e}")
    sys.exit(1)

def extract_qr(file_path):
    if not os.path.exists(file_path):
        return None

    try:
        # Check if it's PDF
        if file_path.lower().endswith('.pdf'):
            doc = fitz.open(file_path)
            for page_num in range(min(2, len(doc))): # Only check first 2 pages
                page = doc[page_num]
                # Render page to image
                pix = page.get_pixmap(dpi=150)
                img = Image.frombytes("RGB", [pix.width, pix.height], pix.samples)
                
                decoded = decode(img)
                for d in decoded:
                    text = d.data.decode('utf-8')
                    if 'impuestos.gob.bo' in text:
                        return text
        else:
            # It's an image
            img = Image.open(file_path)
            decoded = decode(img)
            for d in decoded:
                text = d.data.decode('utf-8')
                if 'impuestos.gob.bo' in text:
                    return text
    except Exception as e:
        print(f"Error scanning: {e}", file=sys.stderr)
        pass
    return None

if __name__ == "__main__":
    if len(sys.argv) > 1:
        res = extract_qr(sys.argv[1])
        if res:
            print(res)
