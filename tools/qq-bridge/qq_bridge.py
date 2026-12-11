#!/usr/bin/env python3
# tp-qq-bridge: NapCat OneBot11 事件 -> 本站查询 API -> 回复 QQ
# 监听 127.0.0.1:3010 接收 NapCat HTTP 上报；通过 OneBot HTTP(127.0.0.1:3000) 发消息。
# 配置从 /var/www/tp/includes/config.php 读取常量（API_KEY / QQ_ALLOWED_USERS / QQ_ALLOWED_GROUPS），
# OneBot token 从 /opt/tp-napcat/secrets.env 读取（ONEBOT_TOKEN=...）。
import json
import os
import re
import threading
import urllib.parse
import urllib.request
from datetime import datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

CONFIG_PHP = os.environ.get("TP_CONFIG_PHP", "/var/www/tp/includes/config.php")
SECRETS_ENV = os.environ.get("TP_NAPCAT_SECRETS", "/opt/tp-napcat/secrets.env")
LOG_FILE = os.environ.get("TP_QQ_LOG", "/var/www/tp/cache/qq.log")
QUERY_URL = os.environ.get("TP_QUERY_URL", "https://tp.huawei.ypvps.com/api/query.php")
ONEBOT_URL = os.environ.get("TP_ONEBOT_URL", "http://127.0.0.1:3000")
LISTEN_PORT = int(os.environ.get("TP_QQ_BRIDGE_PORT", "3010"))
LISTEN_ADDR = os.environ.get("TP_QQ_BRIDGE_ADDR", "127.0.0.1")
MOCK_SEND = os.environ.get("TP_QQ_BRIDGE_MOCK", "") == "1"


def log(line):
    msg = "%s %s\n" % (datetime.now().strftime("%Y-%m-%d %H:%M:%S"), line)
    try:
        with open(LOG_FILE, "a", encoding="utf-8") as f:
            f.write(msg)
    except OSError:
        pass
    print(msg, end="", flush=True)


def read_const(name):
    try:
        with open(CONFIG_PHP, encoding="utf-8", errors="ignore") as f:
            content = f.read()
    except OSError:
        return ""
    m = re.search(
        r"define\(\s*'%s'\s*,\s*'((?:[^'\\]|\\.)*)'\s*\)" % re.escape(name), content
    )
    if not m:
        m = re.search(
            r'define\(\s*\'%s\'\s*,\s*"((?:[^"\\]|\\.)*)"\s*\)' % re.escape(name),
            content,
        )
    if not m:
        return ""
    return m.group(1).replace("\\'", "'").replace("\\\\", "\\")


def read_secret(name):
    try:
        with open(SECRETS_ENV, encoding="utf-8", errors="ignore") as f:
            for line in f:
                line = line.strip()
                if line.startswith(name + "="):
                    return line[len(name) + 1 :].strip().strip('"').strip("'")
    except OSError:
        pass
    return ""


def parse_id_list(value):
    return {x.strip() for x in re.split(r"[,\s]+", value or "") if x.strip()}


def extract_text(event):
    """返回 (纯文本, 是否@了机器人)。兼容 message 数组段与 raw_message。"""
    self_id = str(event.get("self_id", ""))
    message = event.get("message")
    at_me = False
    if isinstance(message, list):
        parts = []
        for seg in message:
            if not isinstance(seg, dict):
                continue
            data = seg.get("data") or {}
            if seg.get("type") == "text":
                parts.append(str(data.get("text", "")))
            elif seg.get("type") == "at":
                if str(data.get("qq", "")) == self_id:
                    at_me = True
        return "".join(parts).strip(), at_me
    raw = str(event.get("raw_message") or message or "")
    if self_id and ("[CQ:at,qq=%s]" % self_id) in raw:
        at_me = True
    raw = re.sub(r"\[CQ:[^\]]*\]", "", raw)
    return raw.strip(), at_me


def parse_query(text):
    """返回查询词或 None（非查询格式不回复）。"""
    text = text.strip()
    if text.startswith("查询"):
        rest = text[2:].strip(" :：")
        return rest if rest else ""
    parts = text.split(None, 1)
    if len(parts) == 2 and len(parts[0]) <= 20 and "\n" not in text:
        return text
    return None


def do_query(query_text):
    api_key = read_const("API_KEY")
    if not api_key:
        return None, "api_key_missing"
    data = urllib.parse.urlencode({"key": api_key, "text": query_text}).encode()
    req = urllib.request.Request(QUERY_URL, data=data, method="POST")
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            payload = json.loads(resp.read().decode("utf-8", "ignore"))
    except Exception as e:  # noqa: BLE001
        return None, "query_error:%s" % e
    if payload.get("success"):
        return payload.get("text") or payload.get("message") or "", "total=%s" % payload.get(
            "total", "?"
        )
    return payload.get("message") or "查询失败", "not_found"


def send_reply(event, text):
    if len(text) > 1800:
        text = text[:1800] + "\n…（结果过长已截断）"
    if event.get("message_type") == "group":
        action, params = "send_group_msg", {"group_id": event.get("group_id"), "message": text}
    else:
        action, params = "send_private_msg", {"user_id": event.get("user_id"), "message": text}
    if MOCK_SEND:
        log("MOCK_SEND action=%s params=%s" % (action, json.dumps(params, ensure_ascii=False)[:300]))
        return True
    token = read_secret("ONEBOT_TOKEN")
    req = urllib.request.Request(
        ONEBOT_URL + "/" + action,
        data=json.dumps(params).encode(),
        headers={
            "Content-Type": "application/json",
            **({"Authorization": "Bearer " + token} if token else {}),
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=15) as resp:
            body = resp.read().decode("utf-8", "ignore")
        ok = '"status":"ok"' in body.replace(" ", "") or '"retcode":0' in body.replace(" ", "")
        if not ok:
            log("send_failed action=%s resp=%s" % (action, body[:200]))
        return ok
    except Exception as e:  # noqa: BLE001
        log("send_error action=%s err=%s" % (action, e))
        return False


def handle_event(event):
    if event.get("post_type") != "message":
        return
    msg_type = event.get("message_type")
    user_id = str(event.get("user_id", ""))
    group_id = str(event.get("group_id", ""))
    if user_id and user_id == str(event.get("self_id", "")):
        return
    text, at_me = extract_text(event)
    if msg_type == "group" and not at_me:
        return
    allowed_users = parse_id_list(read_const("QQ_ALLOWED_USERS"))
    allowed_groups = parse_id_list(read_const("QQ_ALLOWED_GROUPS"))
    if allowed_users and user_id not in allowed_users:
        log("blocked user=%s group=%s text=%s" % (user_id, group_id, text[:50]))
        return
    if msg_type == "group" and allowed_groups and group_id not in allowed_groups:
        log("blocked_group user=%s group=%s" % (user_id, group_id))
        return
    query_text = parse_query(text)
    if query_text is None:
        return
    if query_text == "":
        send_reply(event, "查询格式：查询类型 关键词，如「低保 张三」")
        return
    reply, result = do_query(query_text)
    log(
        "query user=%s group=%s text=%s result=%s"
        % (user_id, group_id or "-", query_text.replace("\n", " ")[:80], result)
    )
    if reply:
        send_reply(event, reply)


class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length) if length else b""
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"status":"ok"}')
        try:
            event = json.loads(body.decode("utf-8", "ignore"))
        except ValueError:
            return
        threading.Thread(target=handle_event, args=(event,), daemon=True).start()

    def do_GET(self):
        self.send_response(200)
        self.send_header("Content-Type", "text/plain; charset=utf-8")
        self.end_headers()
        self.wfile.write("tp-qq-bridge ok\n".encode())

    def log_message(self, *args):
        pass


if __name__ == "__main__":
    log("tp-qq-bridge start addr=%s port=%d mock=%s" % (LISTEN_ADDR, LISTEN_PORT, MOCK_SEND))
    ThreadingHTTPServer((LISTEN_ADDR, LISTEN_PORT), Handler).serve_forever()
