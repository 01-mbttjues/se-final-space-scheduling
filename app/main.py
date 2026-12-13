
from datetime import date, timedelta,datetime,timezone
from pathlib import Path

from fastapi import FastAPI, Request, Depends, HTTPException, Form
from fastapi.templating import Jinja2Templates

from sqlalchemy.orm import Session

from app.database import SessionLocal
from app.models import (
    Room,
    Reservation,
    ReservationItem,
    Item,
    User,
    ReservationComment,
    BorrowingRecord,
)
from datetime import date
from fastapi import Form, HTTPException
from fastapi.responses import JSONResponse, RedirectResponse, PlainTextResponse
from fastapi.staticfiles import StaticFiles
from starlette.middleware.sessions import SessionMiddleware
from sqlalchemy.exc import IntegrityError
from app.auth import hash_password, verify_password

app = FastAPI(
    title="Space Reservation System",
    description="Room and Item Reservation System",
    version="1.0.0"
)

BASE_DIR = Path(__file__).resolve().parent
app.mount("/static", StaticFiles(directory=BASE_DIR.parent / "static"), name="static")
templates = Jinja2Templates(directory=BASE_DIR.parent / "templates")

def get_db():
    db = SessionLocal()

    try:
        yield db
    finally:
        db.close()

@app.get("/")
def home(request: Request, db: Session = Depends(get_db)):
    user_id = request.session.get("user_id")
    user = db.query(User).filter(User.id == user_id).first() if user_id else None
    if user and user.role == "admin":
        return RedirectResponse("/admin/reservations", status_code=303)
    if user:
        return RedirectResponse("/weekly-availability", status_code=303)
    return RedirectResponse("/login", status_code=303)


@app.middleware("http")
async def authentication_middleware(request: Request, call_next):
    path = request.url.path
    public_paths = {"/login", "/register", "/logout", "/health", "/"}
    if path.startswith(("/static/", "/favicon")) or path in public_paths or path.startswith(("/docs", "/openapi.json", "/redoc")):
        return await call_next(request)

    user_id = request.session.get("user_id")
    if not user_id:
        return RedirectResponse(url="/login", status_code=303)

    db = SessionLocal()
    try:
        user = db.query(User).filter(User.id == user_id).first()
        if not user:
            request.session.clear()
            return RedirectResponse(url="/login", status_code=303)
        request.state.user = user
        if path.startswith("/admin/") and user.role != "admin":
            return PlainTextResponse("403 Forbidden: Admin access required", status_code=403)
        if not path.startswith("/admin/") and user.role == "admin" and path not in {"/health"}:
          
            if path.startswith(("/reservations", "/weekly-availability", "/api/rooms")):
                return RedirectResponse(url="/admin/reservations", status_code=303)
        return await call_next(request)
    finally:
        db.close()

import os
app.add_middleware(
    SessionMiddleware,
    secret_key=os.getenv("SECRET_KEY") or "CHANGE-ME-BEFORE-DEPLOYMENT-USE-A-LONG-RANDOM-SECRET",
    same_site="lax",
    https_only=os.getenv("SESSION_HTTPS_ONLY", "false").lower() == "true",
)

@app.get("/register")
def register_page(request: Request):
    return templates.TemplateResponse(request=request, name="register.html", context={"error": None})

@app.post("/register")
def register(
    request: Request,
    student_id: str = Form(...),
    email: str = Form(...),
    full_name: str = Form(...),
    password: str = Form(...),
    confirm_password: str = Form(...),
    db: Session = Depends(get_db),
):
    student_id = student_id.strip()
    email = email.strip().lower()
    full_name = full_name.strip()
    if not all([student_id, email, full_name, password]):
        return templates.TemplateResponse(request=request, name="register.html", context={"error": "All fields are required."}, status_code=400)
    if password != confirm_password:
        return templates.TemplateResponse(request=request, name="register.html", context={"error": "Passwords do not match."}, status_code=400)
    if len(password) < 8:
        return templates.TemplateResponse(request=request, name="register.html", context={"error": "Password must be at least 8 characters."}, status_code=400)
    exists = db.query(User).filter((User.student_id == student_id) | (User.email == email)).first()
    if exists:
        return templates.TemplateResponse(request=request, name="register.html", context={"error": "Student ID or email is already registered."}, status_code=400)
    user = User(student_id=student_id, email=email, full_name=full_name, password_hash=hash_password(password), role="student", is_approved=True)
    try:
        db.add(user)
        db.commit()
        db.refresh(user)
    except IntegrityError:
        db.rollback()
        return templates.TemplateResponse(request=request, name="register.html", context={"error": "Student ID or email is already registered."}, status_code=400)
    request.session.clear()
    request.session["user_id"] = user.id
    return RedirectResponse(url="/weekly-availability", status_code=303)


@app.get("/login")
def login_page(request: Request):
    return templates.TemplateResponse(request=request, name="login.html", context={"error": None})


@app.post("/login")
def login(
    request: Request,
    student_id: str = Form(...),
    password: str = Form(...),
    db: Session = Depends(get_db),
):
    user = db.query(User).filter(User.student_id == student_id.strip()).first()
    if not user or not verify_password(password, user.password_hash):
        return templates.TemplateResponse(request=request, name="login.html", context={"error": "Invalid Student ID or password."}, status_code=401)
    request.session.clear()
    request.session["user_id"] = user.id
    destination = "/admin/reservations" if user.role == "admin" else "/weekly-availability"
    return RedirectResponse(url=destination, status_code=303)


@app.post("/logout")
def logout(request: Request):
    request.session.clear()
    return RedirectResponse(url="/login", status_code=303)

@app.get("/weekly-availability")
def weekly_availability(
    request: Request,
    db: Session = Depends(get_db)
):
    rooms = (
        db.query(Room)
        .order_by(Room.room_number)
        .all()
    )

    return templates.TemplateResponse(
        request=request,
        name="weekly_availability.html",
        context={"rooms": rooms},
    )

@app.get("/reservations/new")
def new_reservation(
    request: Request,
    db: Session = Depends(get_db)
):
    rooms = db.query(Room).order_by(Room.room_number).all()

    items = db.query(Item).order_by(Item.item_name).all()

    return templates.TemplateResponse(
        request=request,
        name="reservation_form.html",
        context={
            "rooms": rooms,
            "items": items
        }
    )

@app.get("/reservations/history")
def student_reservation_history(
    request: Request,
    db: Session = Depends(get_db)
):
    student = request.state.user

    reservation_records = (
        db.query(Reservation, Room)
        .join(Room, Reservation.room_id == Room.id)
        .filter(Reservation.user_id == student.id)
        .order_by(Reservation.reservation_date.desc())
        .all()
    )

    reservations = []

    for reservation, room in reservation_records:

        item_records = (
            db.query(ReservationItem, Item)
            .join(Item, ReservationItem.item_id == Item.id)
            .filter(
                ReservationItem.reservation_id == reservation.id
            )
            .all()
        )

        items = []

        for reservation_item, item in item_records:

            borrowing = (
                db.query(BorrowingRecord)
                .filter(
                    BorrowingRecord.reservation_item_id
                    == reservation_item.id
                )
                .first()
            )

            if not borrowing:
                item_status = "Not Checked Out"
                checkout_time = None
                return_time = None

            elif borrowing.returned_at:
                item_status = "Returned"
                checkout_time = borrowing.checked_out_at
                return_time = borrowing.returned_at

            elif borrowing.checked_out_at:
                item_status = "Borrowed"
                checkout_time = borrowing.checked_out_at
                return_time = None

            else:
                item_status = "Not Checked Out"
                checkout_time = None
                return_time = None

            items.append({
                "item_name": item.item_name,
                "quantity": reservation_item.quantity,
                "status": item_status,
                "checked_out_at": checkout_time,
                "returned_at": return_time
            })

        review_comments = (
            db.query(ReservationComment)
            .filter(ReservationComment.reservation_id == reservation.id)
            .order_by(ReservationComment.created_at.desc())
            .all()
        )

        reservations.append({
            "room_number": room.room_number,
            "reservation_date": reservation.reservation_date,
            "start_time": reservation.start_time,
            "end_time": reservation.end_time,
            "status": reservation.status,
            "borrowed_items": items,
            "review_comments": review_comments,
        })

    return templates.TemplateResponse(
        request=request,
        name="reservation_history.html",
        context={
            "reservations": reservations,
            "timedelta":timedelta,
            "view_mode": "student"
        }
    )
  
@app.get("/api/rooms/{room_id}/weekly-availability")
def get_weekly_availability(
    room_id: int,
    db: Session = Depends(get_db)
):

    room = db.query(Room).filter(
        Room.id == room_id
    ).first()

    if room is None:
        raise HTTPException(
            status_code=404,
            detail="Room not found"
        )

    today = date.today()
    week_start = today - timedelta(days=today.weekday())
    week_end = week_start + timedelta(days=6)

    reservations = db.query(Reservation).filter(
        Reservation.room_id == room_id,
        Reservation.reservation_date >= week_start,
        Reservation.reservation_date <= week_end,
        Reservation.status == "Approved"
    ).all()

    booking_data = []

    for reservation in reservations:
        booking_data.append({
            "date": reservation.reservation_date.isoformat(),
            "start_time": reservation.start_time.strftime("%H:%M"),
            "end_time": reservation.end_time.strftime("%H:%M"),
            "status": reservation.status
        })

    return {
        "room_number": room.room_number,
        "room_name": room.room_name,
        "week_start": week_start.isoformat(),
        "week_end": week_end.isoformat(),
        "reservations": booking_data
    }
@app.post("/reservations")
async def create_reservation(
    request: Request,
    room_id: int = Form(...),
    reservation_date: date = Form(...),
    start_time: str = Form(...),
    end_time: str = Form(...),
    db: Session = Depends(get_db)
):
    form = await request.form()

    item_ids = form.getlist("item_ids")

    user = request.state.user
    if user.role != "student":
        raise HTTPException(status_code=403, detail="Student access required")

    room = db.query(Room).filter(
        Room.id == room_id
    ).first()

    if room is None:
        raise HTTPException(
            status_code=404,
            detail="Room not found"
        )

    from datetime import time

    try:
        start = time.fromisoformat(start_time)
        end = time.fromisoformat(end_time)
    except ValueError:
        raise HTTPException(
            status_code=400,
            detail="Invalid time format"
        )

    if start >= end:
        raise HTTPException(
            status_code=400,
            detail="End time must be later than start time"
        )
   
    conflict = db.query(Reservation).filter(
        Reservation.room_id == room_id,
        Reservation.reservation_date == reservation_date,
        Reservation.status.in_(["Pending", "Approved"]),
        Reservation.start_time < end,
        Reservation.end_time > start
    ).first()

    if conflict:
        raise HTTPException(
            status_code=409,
            detail="This room is already reserved during the selected time"
        )

    selected_items = []

    try:
        selected_ids = [int(item_id) for item_id in item_ids]
    except ValueError:
        raise HTTPException(
            status_code=400,
            detail="Invalid item ID"
        )

    if len(selected_ids) != len(set(selected_ids)):
        raise HTTPException(
            status_code=400,
            detail="Duplicate items are not allowed"
        )

    if selected_ids:
        selected_items = db.query(Item).filter(
            Item.id.in_(selected_ids)
        ).all()

        if len(selected_items) != len(selected_ids):
            raise HTTPException(
                status_code=400,
                detail="One or more items were not found"
            )

    selected_quantities = {}

    for item in selected_items:

        quantity_value = form.get(f"quantity_{item.id}")

        try:
            quantity = int(quantity_value)
        except (TypeError, ValueError):
            raise HTTPException(
                status_code=400,
                detail=f"Invalid quantity for {item.item_name}"
            )

        if quantity < 1:
            raise HTTPException(
                status_code=400,
                detail="Quantity must be at least 1"
            )

        existing_records = (
            db.query(ReservationItem, Reservation)
            .join(
                Reservation,
                ReservationItem.reservation_id == Reservation.id
            )
            .filter(
                ReservationItem.item_id == item.id,
                Reservation.reservation_date == reservation_date,
                Reservation.status.in_(["Pending", "Approved"]),
                Reservation.start_time < end,
                Reservation.end_time > start
            )
            .all()
        )

        already_reserved = sum(
            record.quantity
            for record, reservation in existing_records
        )

        available_quantity = (
            item.total_quantity - already_reserved
        )

        if quantity > available_quantity:
            raise HTTPException(
                status_code=409,
                detail=(
                    f"Not enough {item.item_name}. "
                    f"Available: {available_quantity}"
                )
            )

        selected_quantities[item.id] = quantity

    reservation = Reservation(
        user_id=user.id,
        room_id=room.id,
        reservation_date=reservation_date,
        start_time=start,
        end_time=end,
        status="Pending"
    )

    try:
        db.add(reservation)
        db.flush()

        for item in selected_items:
          reservation_item = ReservationItem(
          reservation_id=reservation.id,
          item_id=item.id,
          quantity=selected_quantities[item.id]
          )
          db.add(reservation_item)

        db.commit()
        db.refresh(reservation)

        return {
            "message": "Reservation submitted successfully",
            "reservation_id": reservation.id,
            "status": reservation.status
        }

    except Exception:
        db.rollback()
        raise HTTPException(
            status_code=500,
            detail="Failed to save reservation"
        )
@app.get("/admin/items")
def admin_items(
    request: Request,
    db: Session = Depends(get_db)
):

    items = db.query(Item).order_by(
        Item.item_name
    ).all()

    return templates.TemplateResponse(
        request=request,
        name="admin_items.html",
        context={
            "items": items
        }
    )
    
@app.post("/admin/items")
async def update_admin_items(
    request: Request,
    db: Session = Depends(get_db)
):
   
    form = await request.form()

    items = db.query(Item).all()

    # 3. Validate all quantities first
    updated_quantities = {}

    for item in items:
        quantity_value = form.get(
            f"quantity_{item.id}"
        )

        try:
            quantity = int(quantity_value)
        except (TypeError, ValueError):
            return templates.TemplateResponse(
                request=request,
                name="admin_items.html",
                context={
                    "items": items,
                    "error_message":
                        f"Invalid quantity for {item.item_name}"
                },
                status_code=400
            )

        if quantity < 0:
            return templates.TemplateResponse(
                request=request,
                name="admin_items.html",
                context={
                    "items": items,
                    "error_message":
                        "Quantity cannot be negative"
                },
                status_code=400
            )

        reserved_records = (
            db.query(ReservationItem)
            .join(
                Reservation,
                ReservationItem.reservation_id == Reservation.id
            )
            .filter(
                ReservationItem.item_id == item.id,
                Reservation.status.in_(["Pending", "Approved"])
            )
            .all()
        )

        already_reserved = sum(
            record.quantity
            for record in reserved_records
        )

        if quantity < already_reserved:
            return templates.TemplateResponse(
                request=request,
                name="admin_items.html",
                context={
                    "items": items,
                    "error_message": (
                        f"Cannot reduce {item.item_name} to "
                        f"{quantity}. At least "
                        f"{already_reserved} is required by "
                        "existing reservations."
                    )
                },
                status_code=400
            )

        updated_quantities[item.id] = quantity

    try:
        for item in items:
            item.total_quantity = (
                updated_quantities[item.id]
            )

        db.commit()

    except Exception:
        db.rollback()

        return templates.TemplateResponse(
            request=request,
            name="admin_items.html",
            context={
                "items": items,
                "error_message":
                    "Failed to update item quantities"
            },
            status_code=500
        )

    return RedirectResponse(
        url="/admin/items",
        status_code=303
    )
    
@app.get("/admin/reservations")
def admin_reservations(
    request: Request,
    db: Session = Depends(get_db)
):
    print("ADMIN RESERVATIONS ROUTE HIT")

    reservation_records = (
        db.query(Reservation, Room, User)
        .join(Room, Reservation.room_id == Room.id)
        .join(User, Reservation.user_id == User.id)
        .order_by(Reservation.id.desc())
        .all()
    )

    reservations = []

    for reservation, room, user in reservation_records:

        item_records = (
            db.query(ReservationItem, Item)
            .join(
                Item,
                ReservationItem.item_id == Item.id
            )
            .filter(
                ReservationItem.reservation_id == reservation.id
            )
            .all()
        )

        items = []

        for reservation_item, item in item_records:
            items.append({
                "item_name": item.item_name,
                "quantity": reservation_item.quantity
            })

        reservations.append({
            "id": reservation.id,
            "room_number": room.room_number,
            "student_id": user.student_id,
            "reservation_date": reservation.reservation_date,
            "start_time": reservation.start_time,
            "end_time": reservation.end_time,
            "status": reservation.status,
            "items": items
        })

    return templates.TemplateResponse(
    request=request,
    name="admin_reservations.html",
    context={
        "reservations": reservations
    }
)

@app.post("/admin/reservations/{reservation_id}/review")
async def review_reservation(
    reservation_id: int,
    request: Request,
    db: Session = Depends(get_db)
):

    form = await request.form()

    action = form.get("action")
    comment = form.get("comment", "").strip()

    if action not in ["Approved", "Rejected"]:
        raise HTTPException(
            status_code=400,
            detail="Invalid reservation action"
        )

    reservation = db.query(Reservation).filter(
        Reservation.id == reservation_id
    ).first()

    if not reservation:
        raise HTTPException(
            status_code=404,
            detail="Reservation not found"
        )

    if reservation.status != "Pending":
        raise HTTPException(
            status_code=400,
            detail="This reservation has already been reviewed"
        )

    admin = request.state.user

    try:
        reservation.status = action

        review_comment = ReservationComment(
            reservation_id=reservation.id,
            admin_id=admin.id,
            comment=comment
        )

        db.add(review_comment)
        db.commit()

    except Exception:
        db.rollback()
        raise HTTPException(
            status_code=500,
            detail="Failed to review reservation"
        )

    return RedirectResponse(
        url="/admin/reservations",
        status_code=303
    )
@app.get("/admin/borrowing")
def admin_borrowing(
    request: Request,
    db: Session = Depends(get_db)
):
    reservation_records = (
        db.query(Reservation, Room, User)
        .join(Room, Reservation.room_id == Room.id)
        .join(User, Reservation.user_id == User.id)
        .filter(Reservation.status == "Approved")
        .order_by(Reservation.reservation_date.asc())
        .all()
    )

    reservations = []

    for reservation, room, user in reservation_records:

        item_records = (
            db.query(ReservationItem, Item)
            .join(Item, ReservationItem.item_id == Item.id)
            .filter(
                ReservationItem.reservation_id == reservation.id
            )
            .all()
        )

        items = []

        for reservation_item, item in item_records:

            borrowing_record = (
                db.query(BorrowingRecord)
                .filter(
                    BorrowingRecord.reservation_item_id
                    == reservation_item.id
                )
                .first()
            )

            if not borrowing_record:
                status = "Not Checked Out"

            elif borrowing_record.returned_at is not None:
                status = "Returned"

            elif borrowing_record.checked_out_at is not None:
                status = "Borrowed"

            else:
                status = "Not Checked Out"

            items.append({
    "reservation_item_id": reservation_item.id,
    "item_name": item.item_name,
    "quantity": reservation_item.quantity,
    "status": status
})

        reservations.append({
    "id": reservation.id,
    "room_number": room.room_number,
    "student_id": user.student_id,
    "reservation_date": reservation.reservation_date,
    "start_time": reservation.start_time,
    "end_time": reservation.end_time,
    "borrowed_items": items
})

    return templates.TemplateResponse(
        request=request,
        name="admin_borrowing.html",
        context={
            "reservations": reservations
        }
    )
@app.post("/admin/borrowing/{reservation_item_id}/checkout")
def checkout_item(
    reservation_item_id: int,
    request: Request,
    db: Session = Depends(get_db)
):
    reservation_item = (
        db.query(ReservationItem)
        .join(Reservation)
        .filter(
            ReservationItem.id == reservation_item_id,
            Reservation.status == "Approved"
        )
        .first()
    )

    if not reservation_item:
        raise HTTPException(
            status_code=404,
            detail="Approved reservation item not found"
        )

    record = (
        db.query(BorrowingRecord)
        .filter(
            BorrowingRecord.reservation_item_id
            == reservation_item_id
        )
        .first()
    )

    if record and record.checked_out_at is not None:
        raise HTTPException(
            status_code=400,
            detail="Item has already been checked out"
        )

    admin = request.state.user

    try:
        if not record:
            record = BorrowingRecord(
                reservation_item_id=reservation_item_id
            )
            db.add(record)

        record.checked_out_by = admin.id
        record.checked_out_at = datetime.now(timezone.utc)

        db.commit()

    except Exception:
        db.rollback()
        raise HTTPException(
            status_code=500,
            detail="Checkout failed"
        )

    return RedirectResponse(
        url="/admin/borrowing",
        status_code=303
    )
@app.post("/admin/borrowing/{reservation_item_id}/return")
def return_item(
    reservation_item_id: int,
    request: Request,
    db: Session = Depends(get_db)
):
    record = (
        db.query(BorrowingRecord)
        .filter(
            BorrowingRecord.reservation_item_id
            == reservation_item_id
        )
        .first()
    )

    if not record:
        raise HTTPException(
            status_code=404,
            detail="Borrowing record not found"
        )

    if record.checked_out_at is None:
        raise HTTPException(
            status_code=400,
            detail="Item has not been checked out"
        )

    if record.returned_at is not None:
        raise HTTPException(
            status_code=400,
            detail="Item has already been returned"
        )

    admin = request.state.user

    try:
        record.returned_by = admin.id
        record.returned_at = datetime.now(timezone.utc)

        db.commit()

    except Exception:
        db.rollback()
        raise HTTPException(
            status_code=500,
            detail="Return failed"
        )

    return RedirectResponse(
        url="/admin/borrowing",
        status_code=303
    )
@app.get("/admin/borrowing/history")
def admin_borrowing_history(
    request: Request,
    db: Session = Depends(get_db)
):
    reservation_records = (
        db.query(Reservation, Room, User)
        .join(Room, Reservation.room_id == Room.id)
        .join(User, Reservation.user_id == User.id)
        .order_by(Reservation.reservation_date.desc())
        .all()
    )

    reservations = []

    for reservation, room, user in reservation_records:

        item_records = (
            db.query(ReservationItem, Item)
            .join(Item, ReservationItem.item_id == Item.id)
            .filter(
                ReservationItem.reservation_id == reservation.id
            )
            .all()
        )

        items = []

        for reservation_item, item in item_records:

            borrowing = (
                db.query(BorrowingRecord)
                .filter(
                    BorrowingRecord.reservation_item_id
                    == reservation_item.id
                )
                .first()
            )

            if not borrowing:
                item_status = "Not Checked Out"
                checkout_time = None
                return_time = None

            elif borrowing.returned_at:
                item_status = "Returned"
                checkout_time = borrowing.checked_out_at
                return_time = borrowing.returned_at

            elif borrowing.checked_out_at:
                item_status = "Borrowed"
                checkout_time = borrowing.checked_out_at
                return_time = None

            else:
                item_status = "Not Checked Out"
                checkout_time = None
                return_time = None

            items.append({
                "item_name": item.item_name,
                "quantity": reservation_item.quantity,
                "status": item_status,
                "checked_out_at": checkout_time,
                "returned_at": return_time
            })

        review_comments = (
            db.query(ReservationComment)
            .filter(ReservationComment.reservation_id == reservation.id)
            .order_by(ReservationComment.created_at.desc())
            .all()
        )

        reservations.append({
            "room_number": room.room_number,
            "student_id": user.student_id,
            "reservation_date": reservation.reservation_date,
            "start_time": reservation.start_time,
            "end_time": reservation.end_time,
            "status": reservation.status,
            "borrowed_items": items,
            "review_comments": review_comments,
        })

    return templates.TemplateResponse(
        request=request,
        name="reservation_history.html",
        context={
            "reservations": reservations,
            "timedelta": timedelta,
            "view_mode": "admin"
        }
    )