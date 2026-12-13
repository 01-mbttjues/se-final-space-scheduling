from app.database import test_connection

try:
    result = test_connection()

    if result == 1:
        print("Database Connection: Success!")
    else:
        print("Database Connection: Failed!")

except Exception as error:
    print("Database Connection: Error")
    print(error)