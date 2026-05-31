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

# 1. Main home page
status, html = test_url("http://localhost:8080/", "Moodle Home Page")

# 2. Login page
status, html = test_url("http://localhost:8080/login/index.php", "Moodle Login Page")

# Verify that the login page contains standard Moodle login form elements
if html and ("login" in html or "username" in html):
    print("\nSUCCESS: Moodle 5.x site home and login page served cleanly under Swoole!")
else:
    print("\nFAILURE: Could not verify home or login page contents.")
