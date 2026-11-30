# Adhesivewale SMS Gateway

Your own SMS gateway: an Android phone with a SIM sends SMS for the Adhesivewale
website. There is no third-party server, and you own all the code.

```
WooCommerce order ──► WordPress plugin (SMS queue) ◄──polls every 15 s── Android app ──► SIM ──► Customer
                                                    ──► sent / delivered / failed ──►
                         ```

## 1. WordPress plugin

1. Deactivate and delete the old **Adhesivewale SMSGate Notifications** plugin, if you installed it.
2. Go to Plugins → Add New → Upload Plugin, choose `adhesivewale-sms.zip`, then Activate.
3. Open the new **Adhesivewale SMS** menu. Note the **Server URL** and **API key** it shows.
4. Tick which order statuses send an SMS, edit the messages and Save.

## 2. Build the Android app (APK)

**Option A: GitHub (free, no software to install)**
1. Create a private repo on github.com, for example `adhesivewale-sms-app`.
2. Upload everything inside the `android/` folder to the repo root. The `.github` folder must be included.
3. Open the repo's **Actions** tab. "Build APK" runs automatically and takes about 5 minutes.
4. Open the finished run and download the **adhesivewale-sms-apk** artifact. It's a zip containing `app-debug.apk`.

**Option B: Android Studio**
Open the `android/` folder in Android Studio and choose Build → Build APK(s).

## 3. Install on the phone

1. Copy the APK to the phone and open it. Allow "Install unknown apps" when asked.
   The app is installed directly from the APK, not from the Play Store, because Google
   doesn't allow SMS-sending apps on the Play Store.
2. Open **Adhesivewale SMS** and allow the SMS and notification permissions.
3. Paste the Server URL and API key from WordPress, then tap **Save & test connection**.
4. Tap **Start gateway**. A permanent notification shows that it's running.
5. Tap **Disable battery optimisation**. On Xiaomi, Vivo, Oppo, Realme and Samsung phones, also
   set the app's Battery setting to "No restrictions" and turn on Autostart.
6. In WordPress, use **Queue test SMS**. The status should change to sent, then delivered.

## Tips

- Use a dedicated phone and SIM that stay plugged in and connected to Wi-Fi.
- Many Indian prepaid plans cap SMS at about 100 a day. Get an SMS pack if you need more.
- Use this for order and transactional updates. Don't use it for promotional bulk SMS (TRAI DLT rules).
- **Bulk / offer SMS:** go to Adhesivewale SMS → Bulk SMS (Excel/CSV). Upload a .xlsx or .csv file with a
  `phone` column (plus optional `name`, `city`, etc.), write the message using `{name}`, and press Upload.
  Messages go out one at a time with a random gap, only during sending hours, and stop at the daily limit
  you set on the main page. Order SMS always go first. You can Pause, Resume or Cancel any campaign.
- Customers who reply STOP: add their number to the "Do-not-send list" on the main page.
- From your own PHP code you can call: `aw_send_sms('9876543210', 'Hello');`
- Failed messages have a **Retry** link in the Recent messages list.
