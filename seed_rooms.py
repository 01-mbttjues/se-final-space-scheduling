from app.database import SessionLocal
from app.models import Room

# Prebuilt rooms for the Management College.
rooms = [
    
    
    {"room_number": "管228", "room_name": "管228教室", "capacity": 40, "location": "管理學院"},
    {"room_number": "管112", "room_name": "管112教室", "capacity": 30, "location": "管理學院"},
    {"room_number": "管213", "room_name": "管213教室", "capacity": 50, "location": "管理學院"},
    
]


db = SessionLocal()
try:
    for room_data in rooms:
        room = db.query(Room).filter(Room.room_number == room_data["room_number"]).first()
        if room is None:
            db.add(Room(**room_data))
            print(f"Added: {room_data['room_number']}")
        else:
            room.room_name = room_data["room_name"]
            room.capacity = room_data["capacity"]
            room.location = room_data["location"]
            print(f"Updated: {room_data['room_number']}")

    db.commit()
    print("Room data synchronized successfully!")
except Exception as error:
    db.rollback()
    print("Error synchronizing room data:")
    print(error)
finally:
    db.close()
