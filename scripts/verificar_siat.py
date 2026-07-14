import sys
import time
import json
import traceback
import undetected_chromedriver as uc
from selenium.webdriver.common.by import By
from selenium.webdriver.support.ui import WebDriverWait
from selenium.webdriver.support import expected_conditions as EC
from selenium.common.exceptions import TimeoutException, WebDriverException

def scrape_siat(uuid_qr):
    options = uc.ChromeOptions()
    options.add_argument('--headless')
    options.add_argument('--log-level=3')
    
    # Intenta cargar la página en máximo 25 segundos
    driver = uc.Chrome(options=options, version_main=149)
    driver.set_page_load_timeout(25)
    
    driver.execute_cdp_cmd("Page.addScriptToEvaluateOnNewDocument", {
        "source": "window.alert = function(msg) { throw new Error('Bloqueo'); };"
    })
    
    url = f"https://siat.impuestos.gob.bo/rnc/public/datos-contribuyente/{uuid_qr}"
    
    try:
        driver.get(url)
    except TimeoutException:
        driver.quit()
        return {"error_type": "TIMEOUT_PAGE", "message": "La página del SIAT tardó demasiado en cargar. El internet podría estar lento."}
    except WebDriverException as e:
        driver.quit()
        err_msg = str(e)
        if "ERR_INTERNET_DISCONNECTED" in err_msg or "ERR_NETWORK_CHANGED" in err_msg:
            return {"error_type": "NETWORK_ERROR", "message": "Error de conexión a internet en el servidor."}
        else:
            return {"error_type": "SIAT_DOWN", "message": "El servidor del SIAT parece estar caído o inaccesible."}

    # Si la página cargó, esperamos a que aparezcan los datos
    try:
        WebDriverWait(driver, 20).until(
            EC.text_to_be_present_in_element((By.TAG_NAME, "body"), "ACTIVIDAD")
        )
        time.sleep(2)
        html_content = driver.page_source
        driver.quit()
        return {"success": True, "html": html_content}
    except TimeoutException:
        # La página cargó pero los datos no aparecieron en 20s
        html_content = driver.page_source
        driver.quit()
        # Si la página tiene un mensaje de mantenimiento o error interno, podemos detectarlo
        if "Mantenimiento" in html_content or "503" in html_content:
            return {"error_type": "SIAT_DOWN", "message": "El SIAT se encuentra en mantenimiento."}
        return {"error_type": "TIMEOUT_DATA", "message": "El SIAT cargó, pero los datos están tardando demasiado en aparecer."}
    except Exception as e:
        driver.quit()
        return {"error_type": "UNKNOWN", "message": str(e)}

if __name__ == "__main__":
    uuid_qr = sys.argv[1] if len(sys.argv) > 1 else ""
    if not uuid_qr:
        print(json.dumps({"error_type": "INVALID_URL", "message": "No UUID provided"}))
        sys.exit(1)
        
    result = scrape_siat(uuid_qr)
    
    if result.get("success"):
        import os
        script_dir = os.path.dirname(os.path.abspath(__file__))
        output_file = os.path.join(script_dir, "resultado_siat.html")
        with open(output_file, "w", encoding="utf-8") as f:
            f.write(result["html"])
        print(json.dumps(result))
        sys.stdout.flush()
        sys.exit(0)
    else:
        print(json.dumps(result))
        sys.stdout.flush()
        sys.exit(1)
