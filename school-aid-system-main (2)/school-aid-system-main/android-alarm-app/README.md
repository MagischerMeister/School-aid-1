# SchoolAid Alarm Android

Native Android app for receiving SchoolAid alarm pushes.

Setup:

1. Create a Firebase Android app with package `com.schoolaid.alarm`.
2. Put the generated `google-services.json` into `android-alarm-app/app/`.
3. Change `app/src/main/res/values/strings.xml` and set `server_base_url` to the reachable XAMPP URL of the PC/server, for example `http://192.168.178.20/school-aid-system`.
4. Open this folder in Android Studio and build the APK.
5. On the phone, allow notifications and open "Alarm-Berechtigungen" to allow DND access / critical channel settings.

The app receives FCM data messages with `type=school_aid_alarm`, opens a full-screen alarm view, vibrates, and plays the device's default alarm sound.
