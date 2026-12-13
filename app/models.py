
from sqlalchemy import (
    Column,
    Integer,
    String,
    Boolean,
    Date,
    Time,
    DateTime,
    Text,
    ForeignKey,
    UniqueConstraint,
    func,
)

from app.database import Base


# 1. Users Table
class User(Base):
    __tablename__ = "users"

    id = Column(Integer, primary_key=True, index=True)
    student_id = Column(String(30), unique=True, nullable=False)
    email = Column(String(255), unique=True, nullable=False)
    password_hash = Column(String(255), nullable=False)
    full_name = Column(String(100), nullable=False)
    role = Column(String(20), default="student", nullable=False)
    is_approved = Column(Boolean, default=False, nullable=False)


# 2. Rooms Table
class Room(Base):
    __tablename__ = "rooms"

    id = Column(Integer, primary_key=True, index=True)
    room_number = Column(String(30), unique=True, nullable=False)
    room_name = Column(String(100), nullable=False)
    capacity = Column(Integer, nullable=True)
    location = Column(String(255), nullable=True)


# 3. Items Table
class Item(Base):
    __tablename__ = "items"

    id = Column(Integer, primary_key=True, index=True)
    item_name = Column(String(100), unique=True, nullable=False)
    total_quantity = Column(Integer, nullable=False, default=1)


# 4. Reservations Table
class Reservation(Base):
    __tablename__ = "reservations"

    id = Column(Integer, primary_key=True, index=True)

    user_id = Column(
        Integer,
        ForeignKey("users.id"),
        nullable=False
    )

    room_id = Column(
        Integer,
        ForeignKey("rooms.id"),
        nullable=False
    )

    reservation_date = Column(Date, nullable=False)
    start_time = Column(Time, nullable=False)
    end_time = Column(Time, nullable=False)

    status = Column(
        String(20),
        default="Pending",
        nullable=False
    )

    created_at = Column(
        DateTime(timezone=True),
        server_default=func.now()
    )


# 5. Reservation Items Table
class ReservationItem(Base):
    __tablename__ = "reservation_items"

    __table_args__ = (
        UniqueConstraint(
            "reservation_id",
            "item_id",
            name="unique_reservation_item"
        ),
    )

    id = Column(Integer, primary_key=True, index=True)

    reservation_id = Column(
        Integer,
        ForeignKey("reservations.id", ondelete="CASCADE"),
        nullable=False
    )

    item_id = Column(
        Integer,
        ForeignKey("items.id"),
        nullable=False
    )

    quantity = Column(Integer, nullable=False, default=1)


# 6. Reservation Comments Table
class ReservationComment(Base):
    __tablename__ = "reservation_comments"

    id = Column(Integer, primary_key=True, index=True)

    reservation_id = Column(
        Integer,
        ForeignKey("reservations.id", ondelete="CASCADE"),
        nullable=False
    )

    admin_id = Column(
        Integer,
        ForeignKey("users.id"),
        nullable=False
    )

    comment = Column(Text, nullable=False)

    created_at = Column(
        DateTime(timezone=True),
        server_default=func.now()
    )


# 7. Borrowing Records Table
class BorrowingRecord(Base):
    __tablename__ = "borrowing_records"

    id = Column(Integer, primary_key=True, index=True)

    reservation_item_id = Column(
        Integer,
        ForeignKey("reservation_items.id"),
        unique=True,
        nullable=False
    )

    checked_out_by = Column(
        Integer,
        ForeignKey("users.id"),
        nullable=True
    )

    checked_out_at = Column(
        DateTime(timezone=True),
        nullable=True
    )

    returned_by = Column(
        Integer,
        ForeignKey("users.id"),
        nullable=True
    )

    returned_at = Column(
        DateTime(timezone=True),
        nullable=True
    )