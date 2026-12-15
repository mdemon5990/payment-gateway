#!/usr/bin/env python3
"""Extract and syntax-check the checkout page inline JavaScript after PHP substitution."""
from pathlib import Path
import re
import subprocess
import tempfile

source = Path(__file__).with_name("checkout.php").read_text(encoding="utf-8")
match = re.search(r"<script>\s*(.*?)\s*</script>", source, re.S)
if not match:
    raise SystemExit("FAIL: inline checkout script was not found")
js = match.group(1)
replacements = [
    (r'<\?=json_encode\(\$token,.*?\)\?>', '"TESTTOKEN"'),
    (r'<\?=\$optionsJson\?>', '[]'),
    (r'<\?=json_encode\(\$status,.*?\)\?>', '"open"'),
    (r'<\?=\s*\(int\)\$paymentPollIntervalMs\s*\?>', '2000'),
    (r'<\?=\s*\(int\)\$verifyWaitSeconds\s*\?>', '10'),
    (r'<\?=\s*\$isAdminPreview\s*\?\s*\'true\'\s*:\s*\'false\'\s*\?>', 'false'),
    (r'<\?=json_encode\(\$returnLink,.*?\)\?>', '""'),
    (r'<\?=json_encode\(\$cancelLink,.*?\)\?>', '""'),
    (r'<\?=json_encode\(\(string\)\(\$snapshot\[\'payment_note\'\].*?\)\?>', '"পেমেন্টের নির্দেশনা"'),
    (r'<\?=h\(money\(\$amount\)\)\?>', '500.00'),
    (r'<\?=json_encode\(\$orderId,.*?\)\?>', '"INV-TEST"'),
]
for pattern, replacement in replacements:
    js = re.sub(pattern, replacement, js)
remaining = re.findall(r'<\?.*?\?>', js, re.S)
if remaining:
    raise SystemExit("FAIL: unprocessed PHP expressions remain in inline JS: " + repr(remaining))
with tempfile.NamedTemporaryFile("w", suffix=".js", encoding="utf-8", delete=False) as handle:
    handle.write(js)
    path = handle.name
try:
    result = subprocess.run(["node", "--check", path], text=True, capture_output=True)
    if result.returncode:
        raise SystemExit("FAIL: checkout JavaScript syntax error\n" + result.stderr + result.stdout)
finally:
    Path(path).unlink(missing_ok=True)
print("PASS: Checkout inline JavaScript syntax is valid after PHP template substitutions.")
