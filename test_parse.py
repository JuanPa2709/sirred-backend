import re
import json

html = open('C:/Users/juanp/resultado_siat.html', encoding='utf-8').read()

# Extract NIT
nit_match = re.search(r'class="f-s-40[^>]*>(\d+)', html)
nit = nit_match.group(1) if nit_match else "No encontrado"

# Extract other fields like Name, State, etc.
# Typically they are in table rows. Let's find all text inside <span class="f-s-16">
spans_16 = re.findall(r'<span[^>]*class="f-s-16"[^>]*>(.*?)</span>', html)
# The labels might be in <span class="f-s-12">
labels = re.findall(r'<span[^>]*class="f-s-12 c-d-60"[^>]*>(.*?)</span>', html)

# Let's just print them to see the structure
print("NIT:", nit)
for span in spans_16:
    print("DATA:", span)
for label in labels:
    print("LABEL:", label)
