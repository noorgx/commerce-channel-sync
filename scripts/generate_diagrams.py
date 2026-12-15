"""Writes docs/diagrams/architecture.drawio (9 pages). Run: python scripts/generate_diagrams.py
Export: draw.io -x -f png -p <page, from 1> -o docs/diagrams/<n>.png docs/diagrams/architecture.drawio
"""

import pathlib
from xml.sax.saxutils import escape

OUT = pathlib.Path(__file__).resolve().parent.parent / "docs" / "diagrams" / "architecture.drawio"

# One color meaning on every page
OURS = "#1971C2"  # built in this repo
EXT = "#E8590C"  # outside systems and people's tools
DATA = "#2B8A3E"  # data stores, queues, caches
INFRA = "#495057"  # hosting, CI, network
RED = "#C92A2A"  # failure path
GREY = "#868E96"
FILL = {OURS: "#E7F5FF", EXT: "#FFF4E6", DATA: "#EBFBEE", INFRA: "#F1F3F5", RED: "#FFF5F5"}

# AWS architecture icon colors (official categories)
AWS_COMPUTE = "#ED7100"
AWS_DB = "#C925D1"
AWS_STORAGE = "#7AA116"
AWS_NET = "#8C4FFF"
AWS_SEC = "#DD344C"
AWS_MGMT = "#E7157B"
AWS_APP = "#E7157B"


class Page:
    def __init__(self, key, name, w=1500, h=900):
        self.key, self.name, self.w, self.h = key, name, w, h
        self.cells, self.n = [], 1

    def id(self):
        self.n += 1
        return f"{self.key}{self.n}"

    def add(self, style, value="", x=0, y=0, w=120, h=60, parent="1", edge=False, src=None, tgt=None, points=None):
        cid = self.id()
        a = f'id="{cid}" value="{escape(value, {chr(34): "&quot;"})}" style="{style}" parent="{parent}"'
        if edge:
            a += ' edge="1"' + (f' source="{src}"' if src else "") + (f' target="{tgt}"' if tgt else "")
            pts = ""
            if points:
                pts = '<Array as="points">' + "".join(f'<mxPoint x="{px}" y="{py}"/>' for px, py in points) + "</Array>"
            geo = f'<mxGeometry relative="1" as="geometry">{pts}</mxGeometry>'
        else:
            a += ' vertex="1"'
            geo = f'<mxGeometry x="{x}" y="{y}" width="{w}" height="{h}" as="geometry"/>'
        self.cells.append(f"<mxCell {a}>{geo}</mxCell>")
        return cid

    def title(self, text, sub=""):
        self.add("text;html=1;fontSize=20;fontStyle=1;align=left;verticalAlign=middle;", text, 40, 16, 1000, 32)
        if sub:
            self.add("text;html=1;fontSize=12;fontColor=#495057;align=left;verticalAlign=middle;", sub, 40, 46, 1300, 22)

    def box(self, label, x, y, w, h, color, bold=False, size=12):
        return self.add(
            f"rounded=1;arcSize=8;html=1;whiteSpace=wrap;fillColor={FILL.get(color, '#FFFFFF')};strokeColor={color};"
            f"strokeWidth=1.5;fontSize={size};{'fontStyle=1;' if bold else ''}",
            label, x, y, w, h,
        )

    def db(self, label, x, y, w=120, h=74, color=DATA):
        return self.add(
            f"shape=cylinder3;boundedLbl=1;backgroundOutline=1;size=10;html=1;whiteSpace=wrap;fillColor={FILL[color]};"
            f"strokeColor={color};strokeWidth=1.5;fontSize=11;",
            label, x, y, w, h,
        )

    def queue(self, label, x, y, w=150, h=48):
        return self.add(
            f"shape=mxgraph.basic.layered_rect;dx=8;html=1;whiteSpace=wrap;fillColor={FILL[DATA]};strokeColor={DATA};"
            "strokeWidth=1.5;fontSize=11;",
            label, x, y, w, h,
        )

    def redis(self, label, x, y, size=54):
        # Official Redis logo shape from the draw.io "mscae" / "cisco" set is not stable; use the AWS ElastiCache icon.
        return self.aws("elasticache_for_redis", label, x, y, AWS_DB, size)

    def group(self, label, x, y, w, h, color, dashed=True):
        return self.add(
            f"rounded=1;arcSize=3;html=1;fillColor=none;{'dashed=1;' if dashed else ''}strokeColor={color};strokeWidth=2;"
            f"verticalAlign=top;align=left;spacingLeft=10;spacingTop=4;fontStyle=1;fontColor={color};fontSize=12;",
            label, x, y, w, h,
        )

    def aws_group(self, kind, label, x, y, w, h, stroke, dashed=False):
        icons = {"cloud": "group_aws_cloud_alt", "region": "group_region", "vpc": "group_vpc2",
                 "public": "group_security_group", "private": "group_security_group", "az": None}
        icon = icons.get(kind)
        style = (
            f"points=[];outlineConnect=0;html=1;whiteSpace=wrap;fontSize=12;fontStyle=1;container=1;collapsible=0;"
            f"recursiveResize=0;shape=mxgraph.aws4.group;grIcon=mxgraph.aws4.{icon};strokeColor={stroke};fillColor=none;"
            f"verticalAlign=top;align=left;spacingLeft=30;fontColor={stroke};{'dashed=1;' if dashed else 'dashed=0;'}"
            if icon else
            f"rounded=0;html=1;fillColor=none;dashed=1;strokeColor={stroke};verticalAlign=top;align=center;fontColor={stroke};fontSize=12;fontStyle=1;"
        )
        return self.add(style, label, x, y, w, h)

    def aws(self, res, label, x, y, color, size=54):
        return self.add(
            f"sketch=0;outlineConnect=0;fontColor=#232F3E;gradientColor=none;fillColor={color};strokeColor=#ffffff;dashed=0;"
            f"verticalLabelPosition=bottom;verticalAlign=top;align=center;html=1;fontSize=11;fontStyle=0;aspect=fixed;"
            f"shape=mxgraph.aws4.resourceIcon;resIcon=mxgraph.aws4.{res};labelBackgroundColor=#FFFFFF;",
            label, x, y, size, size,
        )

    def person(self, label, x, y):
        return self.add(
            "shape=umlActor;verticalLabelPosition=bottom;verticalAlign=top;html=1;outlineConnect=0;fontSize=12;"
            "strokeColor=#343A40;fillColor=#FFFFFF;",
            label, x, y, 30, 56,
        )

    def arrow(self, s, t, label="", color=GREY, dashed=False, points=None, both=False):
        return self.add(
            f"edgeStyle=orthogonalEdgeStyle;rounded=1;html=1;endArrow=block;endFill=1;strokeColor={color};strokeWidth=1.5;"
            f"fontSize=10;labelBackgroundColor=#FFFFFF;{'dashed=1;' if dashed else ''}{'startArrow=block;startFill=1;' if both else ''}",
            label, edge=True, src=s, tgt=t, points=points,
        )

    def line(self, s, t, label=""):
        return self.add(f"endArrow=none;html=1;strokeColor={GREY};fontSize=10;labelBackgroundColor=#FFFFFF;", label, edge=True, src=s, tgt=t)

    def text(self, label, x, y, w=300, h=24, size=11, bold=False, color="#212529", align="left"):
        return self.add(
            f"text;html=1;whiteSpace=wrap;align={align};verticalAlign=middle;fontSize={size};fontColor={color};"
            f"{'fontStyle=1;' if bold else ''}",
            label, x, y, w, h,
        )

    def legend(self, x, y):
        self.text("Legend", x, y, 120, 20, 12, True)
        for i, (c, t) in enumerate([(OURS, "Built in this repo"), (EXT, "Outside system / user tool"),
                                    (DATA, "Data store / queue / cache"), (INFRA, "Hosting / CI / network"),
                                    (RED, "Failure path")]):
            self.add(f"rounded=1;html=1;fillColor={FILL[c]};strokeColor={c};strokeWidth=1.5;", "", x, y + 26 + i * 22, 16, 14)
            self.text(t, x + 24, y + 21 + i * 22, 190, 22, 11)

    def table(self, title, fields, x, y, color=DATA, w=240):
        h = 26 + 16 * len(fields)
        cid = self.add(
            f"swimlane;fontStyle=1;startSize=26;fillColor={FILL.get(color, '#fff')};strokeColor={color};html=1;fontSize=12;",
            title, x, y, w, h,
        )
        self.add("text;html=1;align=left;verticalAlign=top;spacingLeft=6;fontSize=10;whiteSpace=wrap;",
                 "<br>".join(fields), 0, 26, w, h - 26, parent=cid)
        return cid

    def az(self, path, label, x, y, size=50):
        return self.add(
            f"image;aspect=fixed;html=1;points=[];align=center;fontSize=11;image=img/lib/azure2/{path}.svg;"
            "verticalLabelPosition=bottom;verticalAlign=top;labelBackgroundColor=#FFFFFF;",
            label, x, y, size, size,
        )

    def phone(self, label, x, y, color=OURS):
        return self.add(
            f"shape=mxgraph.android.phone2;strokeWidth=2;html=1;fillColor={FILL[color]};strokeColor={color};"
            "verticalLabelPosition=bottom;verticalAlign=top;fontSize=11;whiteSpace=wrap;",
            label, x, y, 50, 90,
        )

    def state(self, label, x, y, color=OURS, w=150, h=50):
        return self.add(
            f"rounded=1;arcSize=30;html=1;whiteSpace=wrap;fillColor={FILL[color]};strokeColor={color};fontSize=11;",
            label, x, y, w, h,
        )

    def dot(self, x, y):
        return self.add("ellipse;html=1;fillColor=#212529;strokeColor=none;", "", x, y, 20, 20)

    def xml(self):
        edges = [c for c in self.cells if 'edge="1"' in c]
        others = [c for c in self.cells if 'edge="1"' not in c]
        body = '<mxCell id="0"/><mxCell id="1" parent="0"/>' + "".join(edges + others)
        return (
            f'<diagram id="{self.key}" name="{escape(self.name)}"><mxGraphModel dx="{self.w}" dy="{self.h}" grid="1" gridSize="10" '
            f'guides="1" tooltips="1" connect="1" arrows="1" fold="1" page="1" pageScale="1" pageWidth="{self.w}" '
            f'pageHeight="{self.h}" math="0" shadow="0"><root>{body}</root></mxGraphModel></diagram>'
        )


pages = []


def msg(p, xs, a, b, label, y, color="#212529"):
    p.add(f"endArrow=block;endFill=1;html=1;strokeColor={color};fontSize=10;labelBackgroundColor=#FFFFFF;fontColor={color};", label, edge=True)
    p.cells[-1] = p.cells[-1].replace('<mxGeometry relative="1" as="geometry"></mxGeometry>',
        f'<mxGeometry relative="1" as="geometry"><mxPoint x="{xs[a]}" y="{y}" as="sourcePoint"/><mxPoint x="{xs[b]}" y="{y}" as="targetPoint"/></mxGeometry>')


def lifelines(p, cols, top=90, gap=270, x0=60, height=780):
    xs = []
    for i, (n, c) in enumerate(cols):
        x = x0 + i * gap
        xs.append(x + 90)
        p.box(f"<b>{n}</b>", x, top, 180, 40, c)
        p.add(f"line;strokeWidth=1;direction=south;html=1;dashed=1;strokeColor={GREY};", "", x + 89, top + 40, 2, height)
    return xs


# ---------- 1. Context ----------
p = Page("ctx", "1 System context", 1450, 720)
p.title("System context (C4 level 1)", "One warehouse ledger, three sales channels, nothing sold twice")
ops = p.person("Ops team", 60, 170)
buyer = p.person("Shoppers", 1260, 300)
app = p.box("<b>Channel sync</b><br>Laravel 13, Horizon, MySQL, Valkey<br>stock ledger + order intake + pushes", 380, 290, 320, 100, OURS)
shop = p.box("<b>Shopify</b><br>Admin GraphQL 2026-10, webhooks", 860, 110, 280, 60, EXT)
tt = p.box("<b>TikTok Shop</b><br>Open API 202309 / 202507, webhooks", 860, 300, 280, 60, EXT)
amz = p.box("<b>Amazon</b><br>SP-API: Listings Items, Orders 2026-01-01", 860, 490, 280, 60, EXT)
mon = p.box("<b>Prometheus + Grafana</b><br>alerts, dashboard", 380, 110, 320, 60, INFRA)
p.arrow(ops, app, "admin: stock, rules, events")
p.arrow(buyer, shop, "buy", points=[(1290, 140)])
p.arrow(buyer, tt, "buy")
p.arrow(shop, app, "signed webhooks", dashed=True, points=[(800, 140), (800, 310)])
p.arrow(tt, app, "signed webhooks", dashed=True)
p.arrow(app, amz, "searchOrders every 3 min", points=[(540, 520)])
p.arrow(app, shop, "inventorySetQuantities (CAS)", points=[(760, 290), (760, 160)])
p.arrow(mon, app, "scrape /metrics", dashed=True)
p.legend(1180, 470)
pages.append(p)

# ---------- 2. Containers ----------
p = Page("cnt", "2 Containers", 1650, 900)
p.title("Containers (C4 level 2)", "One image, three roles; the simulator stands in for the three APIs locally and in CI")
web = p.box("<b>app</b> Octane on FrankenPHP<br>webhooks, Filament admin, /metrics", 400, 130, 300, 70, OURS)
hz_in = p.box("<b>Horizon: inbound</b><br>ProcessInbox, FetchTiktokOrders,<br>VerifyChannelLevel", 400, 290, 300, 80, OURS)
hz_push = p.box("<b>Horizon: push</b><br>PushStock (one per listing at a time)", 760, 290, 300, 70, OURS)
sched = p.box("<b>scheduler</b><br>poll Amazon (3 min), reconcile (1 min)", 40, 290, 300, 70, OURS)
my = p.db("MySQL 8.4<br>stock_levels, stock_moves, listings,<br>orders, inbox, sync_events", 430, 520, 260, 130)
vk = p.redis("Valkey: queues, rate-limit buckets,<br>locks, metrics counters", 820, 540)
sim = p.box("<b>channel simulator</b> (Node, Fastify)<br>Shopify, TikTok, Amazon APIs + webhooks", 1160, 130, 330, 70, INFRA)
real = p.box("<b>Shopify / TikTok Shop / Amazon</b><br>in production", 1160, 290, 330, 60, EXT)
prom = p.box("Prometheus + Grafana", 40, 130, 300, 60, INFRA)
p.arrow(sim, web, "signed webhooks", dashed=True)
p.arrow(web, my, "inbox (unique delivery id)", points=[(560, 250), (480, 250), (480, 520)])
p.arrow(web, vk, "queue job", points=[(870, 165)])
p.arrow(hz_in, my, "orders, reserve stock")
p.arrow(hz_push, sim, "absolute quantities", points=[(1110, 325), (1110, 165)])
p.arrow(hz_push, real, "", dashed=True)
p.arrow(hz_push, vk, "token buckets")
p.arrow(sched, my, "", points=[(190, 585)])
p.arrow(prom, web, "/metrics", dashed=True)
p.legend(1250, 560)
pages.append(p)

# ---------- 3. Deployment ----------
p = Page("dep", "3 Deployment (AWS)", 1650, 900)
p.title("Deployment: AWS eu-west-2 (Terraform in deploy/terraform)", "Not applied in this showcase: validated in CI")
p.aws_group("cloud", "AWS", 30, 80, 1580, 790, "#232F3E")
p.aws_group("vpc", "VPC 10.40.0.0/16", 60, 120, 1180, 720, AWS_NET)
p.aws_group("public", "Public subnets (2 AZs)", 90, 160, 1120, 150, AWS_NET, dashed=True)
p.aws_group("private", "Private subnets (2 AZs)", 90, 340, 1120, 470, AWS_NET, dashed=True)
alb = p.aws("application_load_balancer", "ALB :443 (/metrics, /horizon blocked)", 200, 200, AWS_NET)
nat = p.aws("nat_gateway", "NAT gateway (outbound API calls)", 700, 200, AWS_NET)
ecs_app = p.aws("fargate", "ECS app x2 (ARM64)", 200, 400, AWS_COMPUTE)
ecs_hz = p.aws("fargate", "ECS Horizon x2", 480, 400, AWS_COMPUTE)
ecs_sc = p.aws("fargate", "ECS scheduler x1", 760, 400, AWS_COMPUTE)
rds = p.aws("rds", "RDS MySQL 8.4 Multi-AZ", 300, 620, AWS_DB)
ec = p.aws("elasticache_for_redis", "ElastiCache Valkey 8 (2 nodes)", 640, 620, AWS_DB)
sqs = p.aws("sqs", "SQS: Amazon ORDER_CHANGE + DLQ", 1320, 300, AWS_APP)
sm = p.aws("secrets_manager", "Secrets Manager: channel keys", 1320, 470, AWS_SEC)
cw = p.aws("cloudwatch", "CloudWatch logs", 1320, 640, AWS_MGMT)
ext = p.box("Shopify / TikTok / Amazon", 1290, 150, 230, 50, EXT)
p.arrow(ext, alb, "webhooks", points=[(1405, 120), (227, 120)])
p.arrow(alb, ecs_app, "HTTPS")
p.arrow(ecs_hz, nat, "API calls")
p.arrow(ecs_app, rds, "")
p.arrow(ecs_hz, ec, "")
p.arrow(ecs_hz, sqs, "poll", dashed=True)
p.arrow(sm, ecs_hz, "secrets at start", dashed=True)
pages.append(p)

# ---------- 4. Data flow ----------
p = Page("flow", "4 Data flow", 1650, 760)
p.title("Data flow: an order on one channel becomes new stock on every channel", "Each step is safe to repeat")
steps = [
    ("Order on TikTok", EXT), ("Signed webhook<br>verified on raw body", OURS), ("inbox row<br>(unique delivery id)", DATA),
    ("Batch fetch: 50 orders<br>per Get Order Detail", OURS), ("Order intake<br>insert, then lock row", OURS),
    ("Guarded reserve<br>reserved <= on_hand", DATA), ("version + 1<br>listings marked dirty", DATA),
]
prev = None
for i, (label, color) in enumerate(steps):
    x = 40 + i * 225
    b = p.db(label, x, 150, 190, 90) if color == DATA else p.box(label, x, 160, 190, 70, color)
    if prev:
        p.arrow(prev, b, "")
    prev = b
fan = [("PushStock: Shopify<br>inventorySetQuantities, CAS", 60), ("PushStock: TikTok<br>INCREMENTAL update", 560), ("PushStock: Amazon<br>patchListingsItem", 1060)]
for label, x in fan:
    b = p.box(label, x, 420, 260, 70, OURS)
    p.arrow(prev, b, "", points=[(1495, 360), (x + 130, 360)])
    bucket = p.redis("token bucket", x + 100, 540, 48)
    p.arrow(b, bucket, "take before call", dashed=True)
p.text("Coalescing: a push reads the ledger when it runs, so 120 changes queued for one SKU send one value.", 60, 680, 1300, 22, 11)
pages.append(p)

# ---------- 5. Sequence ----------
p = Page("seq", "5 Sequence", 1650, 960)
p.title("Sequence: Shopify order, push to Amazon, and the two failure paths", "Throttled is a wait, not a failure; drift is verified before it counts")
cols = [("Shopify", EXT), ("app (webhook)", OURS), ("inbound worker", OURS), ("MySQL", DATA), ("push worker", OURS), ("Amazon", EXT)]
xs = lifelines(p, cols, top=90, gap=255, x0=40, height=820)
y = 170
for a, b, label, c in [
    (0, 1, "POST orders/create (X-Shopify-Hmac-Sha256)", "#212529"), (1, 3, "insert inbox (delivery id unique)", "#212529"),
    (1, 0, "200 in ~40 ms", GREY), (2, 3, "insertOrIgnore order, lock row", "#212529"), (2, 3, "reserve: reserved + 2 <= on_hand", "#212529"),
    (2, 3, "version 8, listings dirty", "#212529"), (4, 3, "read stock v8: sellable 37", "#212529"),
    (4, 5, "patchListingsItem DEFAULT=37", "#212529"), (5, 4, "429 QuotaExceeded", "#C92A2A"),
]:
    msg(p, xs, a, b, label, y, c)
    y += 52
p.text("Throttled: job released after the wait + jitter; it keeps its retries", xs[4] - 40, y - 30, 360, 20, 10, color="#C92A2A")
y += 20
for a, b, label, c in [(4, 5, "patchListingsItem again (bucket says go)", "#212529"), (5, 4, "ACCEPTED", GREY), (4, 3, "pushed_version = 8", "#212529")]:
    msg(p, xs, a, b, label, y, c)
    y += 52
p.text("Drift path: a Shopify inventory webhook that does not match schedules a live read in 15 s, then 10 s later;<br>only a mismatch seen twice with no push owed is recorded, and the ledger value is pushed back.", 60, y + 10, 1200, 40, 11, color="#C92A2A")
pages.append(p)

# ---------- 6. Use cases ----------
p = Page("uc", "6 Use cases", 1400, 760)
p.title("Use cases", "")
ops = p.person("Ops team", 60, 280)
chan = p.person("Channel (webhooks)", 1220, 280)
p.group("Channel sync", 300, 90, 820, 620, OURS)
cases = ["Connect a channel and resync all listings", "Set buffer and share per channel", "Count stock (set on hand)",
         "Choose what a channel edit does (TikTok only)", "See oversold orders and drift", "Retry a dead letter",
         "Receive an order, reserve stock", "Cancel or ship an order", "Report a stock edit made on the channel"]
for i, c in enumerate(cases):
    e = p.add(f"ellipse;whiteSpace=wrap;html=1;fillColor=#E7F5FF;strokeColor={OURS};fontSize=11;", c, 420, 120 + i * 64, 580, 48)
    p.line(ops if i < 6 else chan, e)
pages.append(p)

# ---------- 7. Modules ----------
p = Page("mod", "7 Modules", 1650, 860)
p.title("Modules and their boundaries", "app/Domain: only Inventory changes stock; only Channels talks to providers")
inv = p.table("Inventory", ["StockLedger: reserve, release, ship, setOnHand", "Allocation::published(available, buffer, pct)"], 60, 130, OURS, 330)
orders = p.table("Orders", ["OrderIntake: idempotent, late events ignored", "Mappers: Shopify, TikTok 202507, Amazon 2026", "OrderState: reserved -> shipped | cancelled"], 60, 330, OURS, 330)
sync = p.table("Sync", ["StockPusher: version, CAS retry, metrics", "PushScheduler: dirty listings, force()", "ChannelInventoryEvents: TikTok 71, Shopify levels", "RateLimit\\TokenBucket (Redis Lua)", "Metrics, SyncEvents"], 520, 130, OURS, 360)
ch = p.table("Channels", ["ChannelGateway interface", "ShopifyGateway, TiktokGateway, AmazonGateway", "Signatures (webhooks, TikTok sign)", "PushResult: applied | stale | rejected"], 1000, 130, OURS, 360)
inb = p.table("Inbound + jobs", ["WebhookController -> inbox", "InboxRouter", "ProcessInbox, FetchTiktokOrders", "PushStock, VerifyChannelLevel"], 520, 450, OURS, 360)
adm = p.table("Admin (Filament 5)", ["Channels, Stock, Orders", "Sync events, Dead letters", "SyncOverview widget"], 1000, 450, OURS, 360)
p.arrow(orders, inv, "reserve / release / ship")
p.arrow(sync, inv, "reads ledger")
p.arrow(sync, ch, "setQuantity")
p.arrow(inb, orders, "")
p.arrow(inb, sync, "")
p.arrow(adm, inv, "counts")
pages.append(p)

# ---------- 8. ERD ----------
p = Page("erd", "8 ERD", 1650, 900)
p.title("Data model (MySQL 8.4)", "Constraints carry the rules: CHECK reserved <= on_hand, unique per channel")
prod = p.table("products", ["id PK", "title"], 60, 130)
var = p.table("variants", ["id PK", "product_id FK", "sku UNIQUE", "title"], 60, 300)
stock = p.table("stock_levels", ["variant_id PK FK", "on_hand, reserved", "version", "CHECK reserved <= on_hand"], 60, 520, w=260)
moves = p.table("stock_moves", ["id PK", "variant_id FK", "delta_on_hand, delta_reserved", "reason, reference"], 60, 680, w=260)
chan = p.table("channels", ["id PK", "code UNIQUE", "conflict_rule CHECK", "buffer, allocation_pct", "poll_cursor"], 420, 130, w=260)
lst = p.table("channel_listings", ["id PK", "channel_id FK, variant_id FK", "UNIQUE (channel, variant)", "UNIQUE (channel, external_variant_id)",
              "external ids, product_type", "last_pushed_qty, last_known_channel_qty", "pending_channel_delta", "dirty_version, pushed_version"], 420, 330, w=300)
ordr = p.table("channel_orders", ["id PK", "channel_id FK", "UNIQUE (channel, external_id)", "state CHECK", "channel_updated_at", "oversold"], 820, 130, w=280)
line = p.table("channel_order_lines", ["id PK", "channel_order_id FK", "variant_id FK null", "sku, quantity, reserved_quantity"], 820, 380, w=280)
inbox = p.table("inbox", ["id PK", "channel_id FK", "UNIQUE (channel, delivery_id)", "topic, payload JSON", "processed_at, claimed_until"], 1200, 130, w=280)
ev = p.table("sync_events", ["id PK", "channel_id, variant_id", "kind, message, context JSON"], 1200, 380, w=280)
for a, b in [(var, prod), (stock, var), (lst, chan), (lst, var), (ordr, chan), (line, ordr)]:
    p.arrow(a, b, "")
p.arrow(moves, var, "", points=[(40, 740), (40, 345)])
p.arrow(line, var, "", points=[(960, 560), (330, 560), (330, 365)])
p.arrow(inbox, chan, "", points=[(1340, 100), (520, 100)])
p.arrow(ev, chan, "", points=[(1150, 420), (1150, 115), (640, 115)])
pages.append(p)

# ---------- 9. State machines ----------
p = Page("st", "9 State machines", 1650, 700)
p.title("State machines", "Order: only forward moves, late events ignored. Listing: owes a push while dirty_version > pushed_version")
p.text("<b>Order</b>", 60, 100, 200, 24, 13)
d = p.dot(80, 200)
res = p.state("reserved", 160, 180)
shp = p.state("shipped", 420, 110, DATA)
cnl = p.state("cancelled", 420, 250, INFRA)
p.arrow(d, res, "first event")
p.arrow(res, shp, "IN_TRANSIT / fulfilled / SHIPPED", points=[(235, 135)])
p.arrow(res, cnl, "CANCEL / cancelled_at / CANCELLED", points=[(235, 275)])
p.text("Each channel's statuses map here (see mappers). First seen as shipped: reserve and ship in one transaction.", 60, 340, 640, 40, 11)
p.text("<b>Listing sync</b>", 820, 100, 200, 24, 13)
cur = p.state("current", 880, 180, DATA)
owe = p.state("owes a push", 1150, 180, OURS)
run = p.state("pushing<br>(one at a time)", 1150, 340, OURS)
wait = p.state("throttled<br>(waiting)", 1420, 340, EXT)
p.arrow(cur, owe, "stock change / force")
p.arrow(owe, run, "PushStock")
p.arrow(run, cur, "applied: pushed_version = served version", points=[(955, 365)])
p.arrow(run, wait, "rate limit")
p.arrow(wait, run, "after wait + jitter", points=[(1495, 300), (1240, 300)])
p.arrow(run, owe, "stale CAS: retry vs current", points=[(1300, 270)])
p.legend(60, 450)
pages.append(p)

OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text('<mxfile host="generate_diagrams.py">' + "".join(pg.xml() for pg in pages) + "</mxfile>\n", encoding="utf-8")
print(f"wrote {OUT} ({len(pages)} pages)")
