import json
from playwright.sync_api import sync_playwright
from playwright_stealth import Stealth

def verificar_nit_siat(uuid_qr):
    def block_redirect(route):
        response = route.fetch()
        body = response.text()
        if 'https://www.impuestos.gob.bo' in body:
            body = body.replace("'https://www.impuestos.gob.bo'", "'#'")
            body = body.replace('"https://www.impuestos.gob.bo"', '"#"')
        route.fulfill(response=response, body=body)

    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        page = browser.new_page()
        
        Stealth().apply_stealth_sync(page)
        
        page.on("console", lambda msg: print(f"PAGE LOG: {msg.text}"))
        page.on("dialog", lambda dialog: dialog.accept())
        page.route("**/*.js", block_redirect)
        
        url = f"https://siat.impuestos.gob.bo/rnc/public/datos-contribuyente/{uuid_qr}"
        print(f"Consultando SIAT para UUID: {uuid_qr} ...")
        
        try:
            page.goto(url, wait_until="networkidle", timeout=30000)
        except Exception as e:
            print("Error de navegación:", e)
            
        browser.close()

uuid_prueba = "570c571d-70a4-11f1-86dd-1727e5d77a65"
verificar_nit_siat(uuid_prueba)
