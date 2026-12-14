import os
import re
import json
import psycopg2
from psycopg2.extras import RealDictCursor
from fastapi import FastAPI, HTTPException
from fastapi.middleware.cors import CORSMiddleware

app = FastAPI(title="Tolti School Agentic AI Session & Mid-Term Rollover Service")

allowed_origins = [
    origin.strip()
    for origin in os.getenv("ALLOWED_ORIGINS", "http://localhost:5173").split(",")
    if origin.strip()
]

app.add_middleware(
    CORSMiddleware,
    allow_origins=allowed_origins,
    allow_methods=["*"],
    allow_headers=["*"],
)

# PostgreSQL connection (matches your Laravel .env DB credentials)
DB_CONFIG = {
    "host": os.getenv("DB_HOST", "127.0.0.1"),
    "port": os.getenv("DB_PORT", "5432"),
    "dbname": os.getenv("DB_DATABASE", "campushub_db"),
    "user": os.getenv("DB_USERNAME", "postgres"),
    "password": os.getenv("DB_PASSWORD", ""),
}


def get_conn():
    return psycopg2.connect(**DB_CONFIG, cursor_factory=RealDictCursor)


def ensure_archives_schema(cur):
    cur.execute("""
        CREATE TABLE IF NOT EXISTS academic_archives (
            id SERIAL PRIMARY KEY,
            student_id INTEGER NOT NULL,
            session_year VARCHAR(20) NOT NULL,
            exam_type VARCHAR(30) DEFAULT 'FINAL',
            class_name VARCHAR(255),
            grade INTEGER,
            roll_number VARCHAR(100),
            total_obtained NUMERIC(8,2) DEFAULT 0,
            grand_total INTEGER DEFAULT 0,
            percentage NUMERIC(5,2) DEFAULT 0,
            overall_grade VARCHAR(10),
            final_status VARCHAR(30),
            ai_note TEXT,
            subjects_snapshot JSONB,
            created_at TIMESTAMP DEFAULT NOW()
        )
    """)
    # Safely add exam_type column if table already existed from an earlier run
    cur.execute("""
        ALTER TABLE academic_archives
        ADD COLUMN IF NOT EXISTS exam_type VARCHAR(30) DEFAULT 'FINAL'
    """)


def calculate_grade_and_status(percentage: float, failed_count: int):
    if failed_count >= 2 or percentage < 33:
        return "F", "FAIL"

    if percentage >= 80:
        grade = "A+"
    elif percentage >= 70:
        grade = "A"
    elif percentage >= 60:
        grade = "B"
    elif percentage >= 50:
        grade = "C"
    else:
        grade = "D"

    status = "PROMOTED" if failed_count == 1 else "PASS"
    return grade, status


def find_next_department(departments, current_dept, next_grade: int):
    roman_map = {5: "v", 6: "vi", 7: "vii", 8: "viii", 9: "ix", 10: "x", 11: "xi", 12: "xii"}
    roman = roman_map.get(next_grade, "")

    candidates = [
        d for d in departments
        if re.search(rf"\b{next_grade}\b", d["name"])
        or re.search(rf"\b{next_grade}\b", d["code"])
        or (roman and re.search(rf"\b{roman}\b", d["name"].lower()))
    ]

    if not candidates:
        return None, False

    # 8th -> 9th OR 10th -> 11th: Stream Selection Required on Student Login
    if next_grade in (9, 11):
        pending_dept = next(
            (d for d in candidates if "pending" in d["name"].lower() or "stream" in d["name"].lower()),
            candidates[0],
        )
        return pending_dept, True

    # Regular grades: preserve stream keyword if present
    curr_name = (current_dept["name"] if current_dept else "").lower()
    stream_keywords = ["bio", "computer", "cs", "arts", "science", "pre-medical", "pre-engineering", "ics"]
    matched_stream = next((kw for kw in stream_keywords if kw in curr_name), None)

    if matched_stream:
        for d in candidates:
            if matched_stream in d["name"].lower():
                return d, False

    non_pending = [d for d in candidates if "pending" not in d["name"].lower()]
    return (non_pending[0] if non_pending else candidates[0]), False


def evaluate_school_session(cur):
    cur.execute("SELECT value FROM school_settings WHERE key = 'current_session'")
    row = cur.fetchone()
    current_session = row["value"] if row else "2026"
    next_session = str(int(current_session) + 1)

    cur.execute("SELECT value FROM school_settings WHERE key = 'current_term'")
    term_row = cur.fetchone()
    current_term = (term_row["value"] if term_row else "MID-TERM").upper()

    cur.execute("SELECT id, name, code FROM departments ORDER BY id ASC")
    departments = cur.fetchall()
    dept_map = {d["id"]: d for d in departments}

    cur.execute("""
        SELECT s.id, s.user_id, s.department_id, s.roll_number, s.semester, s.status,
               u.name AS full_name, u.registration_number
        FROM students s
        JOIN users u ON u.id = s.user_id
        WHERE s.status = 'active'
        ORDER BY s.department_id, s.roll_number
    """)
    students = cur.fetchall()

    plan = []
    for st in students:
        cur.execute("""
            SELECT e.id, e.grade, c.title, c.code
            FROM enrollments e
            JOIN courses c ON c.id = e.course_id
            WHERE e.student_id = %s AND e.academic_session = %s AND e.is_archived = FALSE
        """, (st["id"], current_session))
        enrollments = cur.fetchall()

        curr_dept = dept_map.get(st["department_id"])
        curr_grade = int(st["semester"])

        failed_subjects = []
        pending_subjects = 0
        total_obtained = 0.0
        grand_total = 0
        subjects_snapshot = []

        for enr in enrollments:
            raw = enr["grade"]
            title_lower = (enr["title"] or "").lower()
            is_isl_pak = any(k in title_lower for k in ["islamiyat", "islamiat", "pakistan stud", "pak stud"])
            max_marks = 50 if (curr_grade in (9, 10) and is_isl_pak) else 75
            pass_mark = 17 if max_marks == 50 else 33
            grand_total += max_marks

            if raw is None or str(raw).strip() == "":
                pending_subjects += 1
                subjects_snapshot.append({
                    "code": enr["code"],
                    "title": enr["title"],
                    "obtained": None,
                    "total": max_marks,
                    "status": "PENDING",
                })
                continue

            marks = float(raw)
            total_obtained += marks
            is_sub_fail = marks < pass_mark
            if is_sub_fail:
                failed_subjects.append(f"{enr['title']} ({marks}/{pass_mark})")

            subjects_snapshot.append({
                "code": enr["code"],
                "title": enr["title"],
                "obtained": marks,
                "total": max_marks,
                "status": "FAIL" if is_sub_fail else "PASS",
            })

        percentage = round((total_obtained / grand_total) * 100, 2) if grand_total > 0 else 0.0
        overall_grade, result_outcome = calculate_grade_and_status(percentage, len(failed_subjects))

        is_failed_overall = (
            len(enrollments) == 0
            or pending_subjects > 0
            or len(failed_subjects) >= 2
            or percentage < 33
        )

        # MID-TERM MODE: Evaluate Mid-Term standing; class & year stay the same, move to FINAL term
        if current_term == "MID-TERM":
            if len(enrollments) == 0:
                decision = "RETAIN"
                reason = "No subjects enrolled"
            elif pending_subjects > 0:
                decision = "RETAIN"
                reason = f"{pending_subjects} mid-term subject marks pending"
            elif is_failed_overall:
                decision = "RETAIN"
                reason = f"Mid-Term Warning ({percentage}%) — Failed in: {', '.join(failed_subjects)}"
            else:
                decision = "PROMOTE"
                note = (
                    f"Mid-Term Cleared ({percentage}%, 1 subject fail: {', '.join(failed_subjects)})"
                    if len(failed_subjects) == 1
                    else f"Mid-Term Passed ({percentage}%)"
                )
                reason = f"{note} -> Ready for Final Term"

            target_dept = curr_dept
            target_grade = curr_grade
            needs_stream = False
            target_class_label = f"{curr_dept['name']} (Final Term {current_session})" if curr_dept else ""

        # FINAL / ANNUAL MODE: Evaluate promotion to next grade & next session year
        else:
            if is_failed_overall:
                decision = "RETAIN"
                reason = (
                    "No subjects enrolled" if len(enrollments) == 0
                    else f"{pending_subjects} subject marks pending" if pending_subjects > 0
                    else f"Failed in: {', '.join(failed_subjects)}"
                )
                target_dept = curr_dept
                target_grade = curr_grade
                needs_stream = False
            elif curr_grade >= 12:
                decision = "GRADUATE"
                reason = "Completed Grade 12th successfully"
                target_dept = None
                target_grade = 12
                needs_stream = False
            else:
                next_grade = curr_grade + 1
                next_dept, needs_stream = find_next_department(departments, curr_dept, next_grade)
                if not next_dept:
                    decision = "RETAIN"
                    reason = f"Target Class for Grade {next_grade} not created in Admin yet"
                    target_dept = curr_dept
                    target_grade = curr_grade
                    needs_stream = False
                else:
                    decision = "PROMOTE"
                    promo_note = (
                        f"Promoted (1 subject fail: {', '.join(failed_subjects)})"
                        if len(failed_subjects) == 1
                        else "Passed all subjects"
                    )
                    if needs_stream:
                        reason = f"{promo_note} -> Promoted to Class {next_grade}th (Student will select Bio/CS on login)"
                    else:
                        reason = f"{promo_note} -> Promoted to {next_dept['name']}"
                    target_dept = next_dept
                    target_grade = next_grade

            target_class_label = (
                f"Class {target_grade}th (Stream Selection on Login)"
                if needs_stream
                else (target_dept["name"] if target_dept else "Graduated / Alumni")
            )

        plan.append({
            "student_id": st["id"],
            "registration_number": st["registration_number"],
            "roll_number": st["roll_number"],
            "full_name": st["full_name"],
            "current_class": curr_dept["name"] if curr_dept else "",
            "current_grade": curr_grade,
            "enrolled_subjects_count": len(enrollments),
            "total_obtained": total_obtained,
            "grand_total": grand_total,
            "percentage": percentage,
            "decision": decision,
            "target_class": target_class_label,
            "target_department_id": target_dept["id"] if target_dept else None,
            "target_grade": target_grade,
            "needs_stream_selection": needs_stream,
            "reason": reason,
            "archive_payload": {
                "total_obtained": total_obtained,
                "grand_total": grand_total,
                "percentage": percentage,
                "overall_grade": overall_grade,
                "final_status": result_outcome if len(enrollments) > 0 and pending_subjects == 0 else "INCOMPLETE",
                "subjects_snapshot": subjects_snapshot,
            },
        })

    return current_session, next_session, current_term, plan


@app.get("/ai/preview-rollover")
def preview_rollover():
    conn = get_conn()
    try:
        with conn.cursor() as cur:
            current_session, next_session, current_term, plan = evaluate_school_session(cur)
            summary = {
                "promoted": sum(1 for p in plan if p["decision"] == "PROMOTE"),
                "retained": sum(1 for p in plan if p["decision"] == "RETAIN"),
                "graduated": sum(1 for p in plan if p["decision"] == "GRADUATE"),
            }
            clean_plan = [{k: v for k, v in p.items() if k != "archive_payload"} for p in plan]
            return {
                "current_session": current_session,
                "next_session": next_session,
                "current_term": current_term,
                "summary": summary,
                "students": clean_plan,
            }
    finally:
        conn.close()


@app.post("/ai/complete-midterm")
def complete_midterm():
    """
    Archives Mid-Term report cards permanently into academic_archives (exam_type = 'MID-TERM'),
    resets enrollment grades to NULL so teachers can enter Final Term marks for the same subjects,
    keeps students in their current class/session, and switches current_term to 'FINAL'.
    """
    conn = get_conn()
    try:
        with conn.cursor() as cur:
            current_session, next_session, current_term, plan = evaluate_school_session(cur)
            if not plan:
                raise HTTPException(status_code=400, detail="No active students found for Mid-Term closing.")

            ensure_archives_schema(cur)

            # 1. Save permanent Mid-Term report card archive for each student
            for item in plan:
                arch = item["archive_payload"]
                cur.execute("""
                    INSERT INTO academic_archives
                    (student_id, session_year, exam_type, class_name, grade, roll_number, total_obtained, grand_total, percentage, overall_grade, final_status, ai_note, subjects_snapshot, created_at)
                    VALUES (%s, %s, 'MID-TERM', %s, %s, %s, %s, %s, %s, %s, %s, %s, %s::jsonb, NOW())
                """, (
                    item["student_id"],
                    current_session,
                    item["current_class"],
                    item["current_grade"],
                    item["roll_number"],
                    arch["total_obtained"],
                    arch["grand_total"],
                    arch["percentage"],
                    arch["overall_grade"],
                    arch["final_status"],
                    item["reason"],
                    json.dumps(arch["subjects_snapshot"]),
                ))

            # 2. Keep enrolled subjects intact, clear grades to NULL so teachers can upload Final Term marks
            cur.execute("""
                UPDATE enrollments
                SET grade = NULL, updated_at = NOW()
                WHERE academic_session = %s AND is_archived = FALSE
            """, (current_session,))

            # 3. Switch school term from MID-TERM to FINAL (same session year)
            cur.execute("""
                INSERT INTO school_settings (key, value, created_at, updated_at)
                VALUES ('current_term', 'FINAL', NOW(), NOW())
                ON CONFLICT (key) DO UPDATE SET value = 'FINAL', updated_at = NOW()
            """)

        conn.commit()
        return {
            "message": f"Mid-Term {current_session} results archived! Portal is now open for Final Term {current_session} marks.",
            "current_session": current_session,
            "new_term": "FINAL",
            "passed_count": sum(1 for p in plan if p["decision"] == "PROMOTE"),
            "warning_count": sum(1 for p in plan if p["decision"] == "RETAIN"),
        }
    except Exception as e:
        conn.rollback()
        raise HTTPException(status_code=500, detail=str(e))
    finally:
        conn.close()


@app.post("/ai/execute-rollover")
def execute_rollover():
    """
    Archives Final / Annual report cards (exam_type = 'FINAL'), archives current session enrollments,
    promotes/retains/graduates students, advances session year (2026 -> 2027), and resets term to MID-TERM.
    """
    conn = get_conn()
    try:
        with conn.cursor() as cur:
            current_session, next_session, current_term, plan = evaluate_school_session(cur)
            if not plan:
                raise HTTPException(status_code=400, detail="No active students found to rollover.")

            ensure_archives_schema(cur)

            # 1. Save permanent Final report card archive for each student
            for item in plan:
                arch = item["archive_payload"]
                cur.execute("""
                    INSERT INTO academic_archives
                    (student_id, session_year, exam_type, class_name, grade, roll_number, total_obtained, grand_total, percentage, overall_grade, final_status, ai_note, subjects_snapshot, created_at)
                    VALUES (%s, %s, 'FINAL', %s, %s, %s, %s, %s, %s, %s, %s, %s, %s::jsonb, NOW())
                """, (
                    item["student_id"],
                    current_session,
                    item["current_class"],
                    item["current_grade"],
                    item["roll_number"],
                    arch["total_obtained"],
                    arch["grand_total"],
                    arch["percentage"],
                    arch["overall_grade"],
                    arch["final_status"],
                    item["reason"],
                    json.dumps(arch["subjects_snapshot"]),
                ))

            # 2. Archive current session enrollments
            cur.execute("""
                UPDATE enrollments
                SET is_archived = TRUE, updated_at = NOW()
                WHERE academic_session = %s AND is_archived = FALSE
            """, (current_session,))

            # 3. Apply AI Promotion / Retention / Graduation decisions
            for item in plan:
                if item["decision"] == "PROMOTE":
                    cur.execute("""
                        UPDATE students
                        SET department_id = %s,
                            semester = %s,
                            current_session = %s,
                            updated_at = NOW()
                        WHERE id = %s
                    """, (item["target_department_id"], item["target_grade"], next_session, item["student_id"]))

                elif item["decision"] == "RETAIN":
                    cur.execute("""
                        UPDATE students
                        SET current_session = %s,
                            updated_at = NOW()
                        WHERE id = %s
                    """, (next_session, item["student_id"]))

                elif item["decision"] == "GRADUATE":
                    cur.execute("""
                        UPDATE students
                        SET status = 'graduated',
                            current_session = %s,
                            updated_at = NOW()
                        WHERE id = %s
                    """, (next_session, item["student_id"]))

            # 4. Advance session loop (2026 -> 2027 -> 2028 -> ...) and reset term to MID-TERM
            cur.execute("""
                UPDATE school_settings
                SET value = %s, updated_at = NOW()
                WHERE key = 'current_session'
            """, (next_session,))

            cur.execute("""
                INSERT INTO school_settings (key, value, created_at, updated_at)
                VALUES ('current_term', 'MID-TERM', NOW(), NOW())
                ON CONFLICT (key) DO UPDATE SET value = 'MID-TERM', updated_at = NOW()
            """)

        conn.commit()
        return {
            "message": f"Final Session {current_session} archived! School moved to Session {next_session} (Mid-Term).",
            "new_session": next_session,
            "new_term": "MID-TERM",
            "promoted_count": sum(1 for p in plan if p["decision"] == "PROMOTE"),
            "retained_count": sum(1 for p in plan if p["decision"] == "RETAIN"),
            "graduated_count": sum(1 for p in plan if p["decision"] == "GRADUATE"),
        }
    except Exception as e:
        conn.rollback()
        raise HTTPException(status_code=500, detail=str(e))
    finally:
        conn.close()