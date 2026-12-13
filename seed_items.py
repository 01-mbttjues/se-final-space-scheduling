from app.database import SessionLocal
from app.models import Item

# The three existing equipment types and their total quantities.
items = [
    {"item_name": "房間鑰匙", "total_quantity": 10, "old_names": ["Key"]},
    {"item_name": "轉接頭", "total_quantity": 5, "old_names": ["Projector Pen"]},
    {"item_name": "筆記型電腦", "total_quantity": 10, "old_names": ["Laptop"]},
]


db = SessionLocal()
try:
    for item_data in items:
        names_to_match = [item_data["item_name"], *item_data["old_names"]]
        item = db.query(Item).filter(Item.item_name.in_(names_to_match)).first()

        if item is None:
            item = Item(
                item_name=item_data["item_name"],
                total_quantity=item_data["total_quantity"],
            )
            db.add(item)
            print(f"Added: {item_data['item_name']}")
        else:
            item.item_name = item_data["item_name"]
            item.total_quantity = item_data["total_quantity"]
            print(f"Updated: {item_data['item_name']}")

    db.commit()
    print("Item data synchronized successfully!")
except Exception as error:
    db.rollback()
    print("Error synchronizing item data:")
    print(error)
finally:
    db.close()
