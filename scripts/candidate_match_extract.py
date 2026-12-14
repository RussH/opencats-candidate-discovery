#!/usr/bin/env python3
"""Extract bounded, sourced recruitment evidence from already stored CV text."""
import calendar
from datetime import date, datetime
import hashlib
import json
import re
import sys
from pathlib import Path

DICTIONARY = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[1] / "lib/candidate-match-terms.json"
VOCAB = json.loads(DICTIONARY.read_text(encoding="utf-8"))
VOCAB.pop("related")
QUAL_RULES = {name: re.compile(rule, re.I) for name, rule in VOCAB.pop("qualification_rules").items()}
HEADINGS = {
    "employment": r"(?:(?:previous |recent |professional |work )?(?:employment|work|career|job)(?: history| experience| record)?|professional experience|experience|employment and training)",
    "qualifications": r"(?:education(?: and qualifications)?|qualifications(?: and training)?|(?:vocational )?training|certificates|certifications|licen[cs]es|professional development)",
    "skills": r"(?:(?:technical |key |core |professional |relevant |personal )?skills(?: and (?:abilities|experience))?|competencies|technical proficiency)",
    "stop": r"(?:personal (?:details|information|profile)|references|referees|interests and hobbies|interests|hobbies|contact details)",
}
START_DATE = r"(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:tember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)?\.?\s*(?:19|20)\d{2}"
PERIOD = re.compile(rf"\b({START_DATE})\s*(?:[-–—/]|to|until)\s*({START_DATE}|present|current|now|ongoing)\b", re.I)
SINCE = re.compile(rf"\bsince\s+({START_DATE})\b", re.I)
EXPIRY_DATE = re.compile(r"\b(?:20\d{2}-\d{1,2}-\d{1,2}|\d{1,2}[/-]\d{1,2}[/-]20\d{2}|"
                         r"\d{1,2}\s+[A-Za-z]{3,9}\s+20\d{2}|[A-Za-z]{3,9}\s+20\d{2}|\d{1,2}/20\d{2})\b")
SENSITIVE_LINE = re.compile(
    r"\b(?:date of birth|d\.?o\.?b\.?|born on|national insurance|marital status|citizenship|"
    r"nationality|ethnicity|religion|gender|sexual orientation|disability status|"
    r"age\s*[:=]|sex\s*[:=]|health condition|medical history|passport number)\b", re.I
)
EMAIL = re.compile(r"\b[\w.+-]+@[\w.-]+\.[a-z]{2,}\b", re.I)
PHONE = re.compile(r"(?<!\w)(?:\+44[\s.-]?|0)(?:[\s().-]*\d){9,10}(?!\w)")
POSTCODE = re.compile(r"\b[A-Z]{1,2}\d[A-Z\d]?\s*\d[ABD-HJLNP-UW-Z]{2}\b", re.I)
WORK_CONTEXT = re.compile(r"\b(?:used|using|operated|operating|ran|trained|experienced|proficient|"
                          r"responsible|worked|managed|maintained|repair(?:ed)?|installed|programmed|"
                          r"competent|served|handled|duties|experience|skilled|performed)\b", re.I)
NEGATIVE = re.compile(r"\b(?:no experience|no current|do not have|not held|not qualified|not certified|"
                      r"interested in|willing to|would like|want to|would need|desirable|required|"
                      r"expired|in progress|studying towards|working towards|seeking|preferred)\b", re.I)
ROLE_PREFIX = re.compile(r"^\s*(?:(?:current|most recent|previous)\s+)?(?:position|job title|role)\s*[:–-]\s*", re.I)


def normalized(value):
    return re.sub(r"\s+", " ", re.sub(r"[^\w+#&]+", " ", value.casefold())).strip()


def build_lookup(dictionary):
    lookup = {}
    for canonical, aliases in dictionary.items():
        for variant in [canonical, *aliases]:
            branch = lookup
            for token in normalized(variant).split():
                branch = branch.setdefault(token, {})
            branch[""] = canonical
    return lookup


LOOKUPS = {group: build_lookup(dictionary) for group, dictionary in VOCAB.items()}
SECTIONS = {name: re.compile(rf"^\W*{expression}\W*$", re.I) for name, expression in HEADINGS.items()}


def terms(group, text):
    lookup = LOOKUPS[group]
    tokens = normalized(text).split()
    results = {}
    for start, token in enumerate(tokens):
        branch = lookup.get(token)
        best = None
        end = start + 1
        while branch:
            best = branch.get("", best)
            if end == len(tokens):
                break
            branch = branch.get(tokens[end])
            end += 1
        if best:
            results[best] = None
    return results


def clean_lines(text):
    text = text.replace("\r\n", "\n").replace("\r", "\n").replace("|", " ")
    for raw in text.split("\n"):
        if SENSITIVE_LINE.search(raw):
            continue
        line = POSTCODE.sub(" ", PHONE.sub(" ", EMAIL.sub(" ", raw)))
        yield re.sub(r"[^\S\n]+", " ", line).strip()


def job_title(line, allow_uncatalogued=False):
    explicit = bool(ROLE_PREFIX.match(line))
    line = ROLE_PREFIX.sub("", line).strip(" •–-:")
    line = SINCE.sub(" ", PERIOD.sub(" ", line)).strip(" •–-:")
    chunks = re.split(r"\s+(?:at|with|for)\s+|\s+[-–—]\s+|[,;|]", line, maxsplit=1, flags=re.I)
    label = chunks[0].strip()
    if len(label) < 4 or len(label) > 90 or len(label.split()) > 10 or NEGATIVE.search(label):
        return None
    if not explicit and re.search(r"\b(?:i|my|we|worked|working|used|operated|experience|responsible|trained)\b", label, re.I):
        return None
    roles = terms("roles", label)
    if not (explicit or roles or allow_uncatalogued):
        return None
    if not roles and not re.search(r"\b(?:manager|engineer|assistant|operator|technician|coordinator|"
                                   r"supervisor|officer|consultant|specialist|director|analyst|clerk|"
                                   r"driver|worker|administrator|lead|developer|advisor|adviser)\b", label, re.I):
        return None
    return label, next(iter(roles), ""), explicit


def role_dates(line):
    period = PERIOD.search(line)
    if period:
        return [item.strip() for item in period.groups()]
    since = SINCE.search(line)
    return [since[1].strip(), "Present"] if since else []


def qualification_claim(clause, follow_up):
    text = clause + " " + follow_up
    if QUAL_RULES["negative"].search(text):
        return {"status": "unconfirmed"}
    expiry = QUAL_RULES["expiry"].search(text)
    if not expiry:
        return {"status": "stated" if QUAL_RULES["positive"].search(clause) else "mentioned"}
    match = EXPIRY_DATE.search(text, expiry.end())
    if match:
        for fmt in ("%Y-%m-%d", "%d/%m/%Y", "%d-%m-%Y", "%d %b %Y", "%d %B %Y", "%b %Y", "%B %Y", "%m/%Y"):
            try:
                end = datetime.strptime(match[0], fmt).date()
            except ValueError:
                continue
            if "%d" not in fmt:
                end = end.replace(day=calendar.monthrange(end.year, end.month)[1])
            return {"status": "stated" if end >= date.today() else "unconfirmed", "valid_until": end.isoformat()}
    return {"status": "unconfirmed"}


def record_qualifications(claims, line, next_line, section, source):
    follow_up = next_line if QUAL_RULES["follow_up"].search(next_line) else ""
    for clause in QUAL_RULES["clauses"].split(line):
        if section != "qualifications" and not (QUAL_RULES["positive"].search(clause)
                or QUAL_RULES["negative"].search(clause) or QUAL_RULES["expiry"].search(clause) or follow_up):
            continue
        for qualification in terms("qualifications", clause):
            next_terms = terms("qualifications", follow_up)
            linked_status = follow_up if not next_terms or qualification in next_terms else ""
            item = qualification_claim(clause, linked_status)
            if item["status"] == "mentioned":
                continue
            item["attachment"] = source
            previous = claims.get(qualification)
            if previous is None or (previous["status"] == "stated" and
                    (item["status"] == "unconfirmed" or item.get("valid_until", "9999") < previous.get("valid_until", "9999"))):
                claims[qualification] = item


def extract(payload):
    evidence = {"titles": [], "skills": {}, "qualifications": {}, "qualification_claims": {}, "sectors": {}}
    career_lines = []
    seen_documents = set()
    seen_lines = set()
    for document in payload.get("documents", []):
        lines = list(clean_lines(document["text"]))
        checksum = hashlib.sha256(normalized(" ".join(lines)).encode()).digest()
        if not any(lines) or checksum in seen_documents:
            continue
        seen_documents.add(checksum)
        source = int(document["id"])
        section = None
        claims = {}
        for index, line in enumerate(lines):
            if not line:
                continue
            heading = next((name for name, expression in SECTIONS.items() if expression.fullmatch(line)), None)
            if heading is not None:
                section = heading
                continue
            if section == "stop":
                continue
            if line not in seen_lines:
                career_lines.append(line)
                seen_lines.add(line)
            next_line = lines[index + 1] if index + 1 < len(lines) else ""
            record_qualifications(claims, line, next_line, section, source)
            if NEGATIVE.search(line):
                continue
            title = job_title(line, allow_uncatalogued=section == "employment")
            dates = role_dates(line) if title else []
            if not dates and title:
                for nearby in lines[max(0, index - 1):index + 2]:
                    if nearby != line and len(nearby) < 100 and role_dates(nearby):
                        dates = role_dates(nearby)
                        break
            if title and (dates or title[2] or (title[1] and section == "employment")):
                label, occupation, explicit = title
                record = {"label": label, "occupation": occupation, "dates": dates, "attachment": source,
                          "confidence": "dated" if dates else "cv role"}
                identity = (normalized(label), tuple(dates))
                if len(evidence["titles"]) < 18 and not any(
                    (normalized(item["label"]), tuple(item["dates"])) == identity for item in evidence["titles"]
                ):
                    evidence["titles"].append(record)
            if section in ("skills", "employment") or WORK_CONTEXT.search(line):
                for skill in terms("skills", line):
                    evidence["skills"].setdefault(skill, source)
            if section == "employment" or WORK_CONTEXT.search(line):
                for sector in terms("sectors", line):
                    evidence["sectors"].setdefault(sector, source)
        for qualification, claim in claims.items():
            evidence["qualification_claims"].setdefault(qualification, claim)

    evidence["qualifications"] = {
        term: claim["attachment"] for term, claim in evidence["qualification_claims"].items() if claim["status"] == "stated"
    }

    def title_recency(item):
        if not item["dates"]:
            return 0
        end = item["dates"][1]
        year = re.search(r"\d{4}", end)
        return int(year.group()) if year else 9999

    # Prefer the newest CV for current role, but require an explicit date range to call it recent.
    titles = evidence["titles"]
    recent = ""
    if titles:
        dated = [item for item in titles if item["dates"]]
        if dated:
            newest_cv = next((int(document["id"]) for document in payload["documents"] if any(
                item["attachment"] == int(document["id"]) for item in dated
            )), None)
            item = max((item for item in dated if item["attachment"] == newest_cv), key=title_recency)
            recent = item["label"]
        evidence["titles"] = sorted(titles, key=title_recency, reverse=True)
    previous = list(dict.fromkeys(item["label"] for item in titles if item["label"] != recent))
    employment = list(dict.fromkeys(item["occupation"] for item in titles if item["occupation"]))
    return {
        "recent_title": recent, "previous_titles": ", ".join(previous),
        "skills": ", ".join(evidence["skills"]), "qualifications": ", ".join(evidence["qualifications"]),
        "sectors": ", ".join(evidence["sectors"]), "employment": ", ".join(employment),
        "cv_text": "\n".join(career_lines)[:120000], "evidence": evidence
    }


if __name__ == "__main__":
    for request in sys.stdin.buffer:
        try:
            result = extract(json.loads(request.decode("utf-8")))
        except (ValueError, TypeError, KeyError, AttributeError):
            sys.exit("Invalid local CV extractor request.")
        print(json.dumps(result, ensure_ascii=True), flush=True)
