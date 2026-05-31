import urllib.request
import urllib.parse
import http.cookiejar

cookie_jar = http.cookiejar.CookieJar()
handler = urllib.request.HTTPCookieProcessor(cookie_jar)
opener = urllib.request.build_opener(handler)

def test_url(url, description):
    print(f"Testing {description} ({url})...")
    try:
        req = urllib.request.Request(url, headers={'User-Agent': 'Mozilla/5.0'})
        with opener.open(req) as response:
            status = response.status
            content = response.read().decode('utf-8', errors='ignore')
            print(f"-> Status: {status}")
            print(f"-> Cookies in Jar: {[c.name + '=' + c.value[:8] + '...' for c in cookie_jar]}")
            return status, content
    except Exception as e:
        print(f"-> Error: {e}")
        return None, str(e)

# 1. Base URL
status, html = test_url("http://localhost:8080/admin/index.php", "Base Admin Page")

# 2. Redirect Step 1 (sessionstarted=1)
status, html = test_url("http://localhost:8080/admin/index.php?sessionstarted=1&lang=en", "Session Init")

# 3. Redirect Step 2 (sessionstarted=1&sessionverify=1)
status, html = test_url("http://localhost:8080/admin/index.php?sessionstarted=1&sessionverify=1&lang=en", "Session Verification")

# 4. Final page (editadvanced.php)
status, html = test_url("http://localhost:8080/user/editadvanced.php?id=2", "Admin Profile Creation Form")

# Assert that the page contains the admin profile form fields
if html and ("Choose licence" in html or "editadvanced" in html or "mform1" in html):
    print("\nSUCCESS: Moodle 5.x Admin Wizard loaded cleanly!")
else:
    print("\nFAILURE: Could not verify form fields on the final page.")
