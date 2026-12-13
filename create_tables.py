from app.database import Base, engine
from app import models

try:
    Base.metadata.create_all(bind=engine)

    print("Database tables created successfully!")

except Exception as error:
    print("Database table creation failed.")
    print(error)