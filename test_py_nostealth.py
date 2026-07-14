import json
from playwright.sync_api import sync_playwright

def verificar_nit_siat(uuid_qr):
    datos_contribuyente = None

    def handle_response(response):
        nonlocal datos_contribuyente
        if "obtener/qr" in response.url:
            print("¡Encontramos la ruta /obtener/qr!")
            try:
                datos_contribuyente = response.json()
            except Exception as e:
                print("Error parseando JSON:", e)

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
        
        page.on("console", lambda msg: print(f"PAGE LOG: {msg.text}"))
        page.on("dialog", lambda dialog: dialog.accept())
        page.route("**/*.js", block_redirect)
        page.on("response", handle_response)
        
        url = f"https://siat.impuestos.gob.bo/rnc/public/datos-contribuyente/{uuid_qr}"
        print(f"Consultando SIAT para UUID: {uuid_qr} ...")
        
        try:
            page.goto(url, wait_until="networkidle", timeout=30000)
        except Exception as e:
            print("Error de navegación:", e)
            
        browser.close()
        
    return datos_contribuyente

uuid_prueba = "570c571d-70a4-11f1-86dd-1727e5d77a65"
verificar_nit_siat(uuid_prueba)
