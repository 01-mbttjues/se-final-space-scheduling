import getpass
from app.database import SessionLocal
from app.models import User
from app.auth import hash_password

def main():
    student_id = input("Admin Student ID: ").strip()
    email = input("Admin email: ").strip().lower()
    full_name = input("Admin full name: ").strip()
    password = getpass.getpass("Admin password (min 8 chars): ")
    if not all([student_id, email, full_name]) or len(password) < 8:
        raise SystemExit("Please provide all fields and a password of at least 8 characters.")
    db = SessionLocal()
    try:
        existing = db.query(User).filter((User.student_id == student_id) | (User.email == email)).first()
        if existing:
            existing.role = "admin"
            existing.is_approved = True
            existing.password_hash = hash_password(password)
            existing.full_name = full_name
            existing.email = email
        else:
            db.add(User(student_id=student_id, email=email, full_name=full_name, password_hash=hash_password(password), role="admin", is_approved=True))
        db.commit()
        print("Admin account created/updated successfully.")
    except Exception:
        db.rollback()
        raise
    finally:
        db.close()

if __name__ == "__main__":
    main()
