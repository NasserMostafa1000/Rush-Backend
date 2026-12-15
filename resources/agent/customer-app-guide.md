# Rush customer app guide

## 1. What is Rush?
Rush is an on-demand delivery app for the United Arab Emirates. It connects customers who need
something moved across the city with nearby verified drivers (car or motorcycle). Everything is handled
inside the app: choosing a service, setting the pickup and drop-off on a map, seeing the full price
before confirming, paying by card or cash, following the driver live on the map, and receiving a
receipt.
The Rush platform is made of three parts:
- Rush customer app (iOS and Android) — the app described in this guide.
- Rush Driver app — used by drivers to go online, receive order offers, navigate and complete deliveries.
- Rush dashboard — used by the Rush team to manage orders, drivers, prices, promotions and support.
All prices are in UAE Dirham (AED). The app is fully available in English and Arabic
(right-to-left), and follows the language chosen on the phone or in Settings.

## 2. Account types
Type | Who it is for | What is different | 
Personal | Individuals sending, receiving or buying items for themselves. | One order at a time with one pickup and one drop-off. | 
Store | Shops, restaurants and online sellers that deliver to their own customers. | Can create up to 4 orders in one go from one pickup point, set a goods value to collect from each customer, and receive that money in the store balance. | 
- An account is tied to one UAE mobile number (+971). The number can only be registered with one account type; choosing the wrong type at login shows an "account type mismatch" message.
- Login is passwordless: Rush sends a one-time SMS code (via Firebase) to the number.
- A profile holds the name, phone, photo, preferred language and notification settings.
- The account can be deleted at any time from Profile → Delete account.

## 3. Services and prices
Rush offers four services. Every service can be ordered at two speeds:
- Standard — the lowest price. The exact delivery time is shown after a driver accepts the order, because it depends on the orders that driver already has in their queue.
- Rush In Minutes — priority delivery. The estimated delivery time (minutes after pickup) is shown before you confirm.
Service | Standard | Rush In Minutes | Minimum order fee | App commission | 
Send A Package | 15.00 AED / km | 25.00 AED / km | 20 AED | 5 AED | 
Receive A Package | 15.00 AED / km | 25.00 AED / km | 20 AED | 5 AED | 
Personal Shopping | 20.00 AED / km | 35.00 AED / km | 20 AED | 5 AED | 
Request Delivery | 30.00 AED / km | 45.00 AED / km | 20 AED | 5 AED | 
How the delivery fee is calculated
- Distance fee = price per km of the chosen service and speed × road distance of the route (Google Maps road distance, not a straight line).
- Minimum order fee — a fixed amount added to every order on top of the distance fee.
- Vehicle surcharge — Car: 5.00 AED, Motorcycle: 0.00 AED.
- App commission — a fixed platform fee per order.
- Discounts — a promo code and/or loyalty points can reduce the total.
- Tip — optional, 100% goes to the driver.
- Every line is shown separately on the Confirm route and Ready to send screens before you pay. Prices are managed by Rush and can change; the price shown at checkout is the price you pay.

## 4. Payments
Option | How it works | 
Card online | Visa / Mastercard through Stripe. Rush never stores the full card number. The order is created as "awaiting payment" and is sent to drivers as soon as the payment succeeds. | 
Cash — I pay | The sender pays the driver in cash at pickup. The order goes to drivers immediately. | 
Cash — receiver pays | The person receiving the package pays the delivery fee in cash at drop-off. | 
- The confirm button reads Go to pay for card payments and Place order for cash.
- Unpaid card orders are cancelled automatically after 30 minutes. If you choose card and do not finish the payment, the order is cancelled, any promo code is returned and you get a notification.
- Saved cards can be managed under Profile → Payments.
- A refund (for an eligible cancellation) goes back to the original card. Refund timing depends on the bank.

## 5. Placing an order — step by step
### 5.1 Send a Package (Personal)
The order flow has 7 steps. A progress line ("1 of 7 · Route") at the top shows where you are.
- Choose service — Send a Package, Receive a Package or Personal Shopping.
- Delivery type — choose the speed (Rush In Minutes or Standard) and the vehicle (Car or Motorcycle). The price per km of each option is shown.
- Pickup — tap Enter Pickup Location. If you have saved addresses, a list opens to pick one; otherwise, or with Pick a new place on the map, the map opens. On the map you choose Home or Work and enter the building name and the apartment number (Home) or office number (Work). Add optional pickup notes (up to 200 characters) and the sender name and mobile number.
- Drop-off — the same for the delivery point: location, Home/Work, building and apartment/office, optional drop-off notes (200 characters) and the receiver name and mobile number.
- Confirm route — a map with the route, both addresses with Edit buttons, the distance, the full price breakdown, and the delivery time (Rush In Minutes) or a short note that the time will be set after a driver accepts (Standard).
- What are you sending? — what is inside the package (required), a delivery preference (optional: Call on arrival, Don't knock on the door, Leave, Leave it at the reception, Ring the bell), delivery notes, a reminder to seal the package, and the terms checkbox.
- Ready to send? — a full summary (locations and contacts, package, time and payment) with Edit links, the total delivery fee, who pays (card / cash by me / cash by receiver), goods value to collect from the receiver (optional), offers and rewards, and a tip for the driver. Then Go to pay or Place order.
### 5.2 Receive a Package
The same steps as Send, for when something has to be collected from another person or place and brought to you.
Your own address is the drop-off.
### 5.3 Personal Shopping
The driver buys items for you from a shop and delivers them. You enter the shop (pickup), the shopping list and
notes, your drop-off address, and pay the delivery fee. The cost of the items is settled as agreed in the order notes.
### 5.4 Store accounts — multiple orders from one pickup
Store accounts can send (or receive) up to 4 orders at once. The idea: the driver goes to one place, collects
all the orders, and delivers each one to its own customer.
- Number of orders — choose 1 to 4 and the speed and vehicle.
- Pickup — a separate page for the one shared pickup point (usually the store), with notes and the sender contact. It applies to every order.
- One page per order — the customer's drop-off location, what is inside, and the receiver name and phone.
- Confirm route — the full route, the price, and a collection list: for every customer you can enter the goods value the driver must collect (leave empty or 0 for none).
- Review and pay.
### 5.5 Goods value collection (cash on delivery for the goods)
- When you set a goods value, the driver app shows the exact amount to collect at each drop-off before the driver can confirm the delivery.
- If the receiver also pays the delivery fee in cash, the driver collects goods value + delivery fee.
- When the order is completed, the collected amount is deducted from the driver's balance and added to your balance (Profile → Payments). You can request a payout of your balance.
### 5.6 Saved addresses
- Your own pickup address (or your drop-off, for Receive / Shopping) is saved automatically after an order, with the building and apartment/office number. Duplicates are not saved twice. Up to 30 addresses are kept.
- Saved addresses appear when you tap the pickup field, so repeat orders take one tap.
- You can add, edit or delete addresses in Profile → Addresses.

## 6. After the order is placed
Status | Meaning | 
Awaiting payment | Card order waiting for the payment to finish (cancelled after 30 minutes if unpaid). | 
Searching for a driver | The order is offered to the nearest online drivers. The search starts within 5 km and widens step by step if nobody accepts. | 
Driver assigned | A driver accepted. You see their name, photo, vehicle and plate, and can call them. | 
Picked up / On the way | The driver collected the package and is heading to the drop-off. | 
Arrived | The driver reached the drop-off and waits up to 15 minutes for the receiver. | 
Delivered / Completed | The receiver gave the delivery code and the order is closed. | 
Cancelled | Cancelled by you (before a driver accepts), by the system (unpaid card order) or by Rush. | 
- Live tracking — the driver's position updates about every second and the car arrow turns with the driver's direction. You can move the map freely; tap My location to follow the driver again.
- Delivery code — the receiver gets a one-time code by SMS. The driver must enter it to complete the delivery, which proves the right person received the package.
- Change drop-off — when the driver has arrived, the drop-off address can be updated once; extra distance may add a fee.
- Cancelling — possible only before a driver accepts the order. After that, contact support.
- Rating — after delivery you can rate the driver from 1 to 5 stars with a comment.
- Receipt — every order has a receipt (Download receipt) in your language with the Rush logo: order number and date, service, customer and driver, payment status (paid / paid in cash / cash on delivery / not paid / refunded), payment method, who paid the delivery fee, transaction reference, the full route with sender and receiver and any goods value, the full price breakdown and the total. It can be printed or saved as PDF. The receipt link is valid for 7 days.

## 7. Offers, loyalty and invites
- Loyalty points — you earn points through invites (below). Each point is worth 0.1 AED and can be used at checkout (Offers & Rewards).
- Invite friends — share your invite code from Home / Profile. When 3 friends you invited each complete 3 orders, you receive 50 points.
- Promo codes — enter a code at checkout. The discount is shown before you pay. A code used on a cancelled order is returned to you.
- Tips — 5, 10, 15 AED or a custom amount, chosen at checkout. Tips go fully to the driver.

## 8. Every screen in the app
### Splash
Shown while the app starts.
- Rush logo; checks the saved login and opens Home, Welcome or Login.
### Welcome & Onboarding
First launch introduction.
- Short slides about fast pickup and live tracking.
- Language choice (English / العربية).
- Buttons to sign in or create an account.
### Login
Sign in with your phone.
- Choose the account type (Personal or Store).
- Enter the UAE mobile number (+971).
- Continue to receive an SMS code.
### Register
Create a new account.
- Name, phone and account type.
- Accept the Terms and Privacy Policy.
### OTP verification
Confirm the phone number.
- Enter the 6-digit SMS code.
- Resend the code after the countdown.
### Home
The main screen.
- Hero picture and the slogan "Fast, Safe. Anywhere".
- Top bar: AI assistant, support (headset) and notifications (bell).
- Deliver a Package card to start a new order.
- Track Package and Delivery History cards.
- Bottom navigation: Home, Orders, Profile.
### Service picker
Choose what you need.
- Send / Receive a Package and Personal Shopping (Store accounts see the multi-order options).
### Create order (steps)
The 7 steps described in section 5.
- Delivery type, Pickup, Drop-off, Confirm route, What are you sending?, Ready to send?, Payment.
### Location picker (map)
Choose a place precisely.
- Search an address or move the pin.
- Home / Work, building name, apartment or office number.
- Use my current location.
### Payment
Card payment by Stripe.
- Shows the amount before confirming.
### Payment successful / Order confirmed
Shown after a successful order.
- Order number, route, who receives it, total paid.
- Buttons: Track order, Download receipt, Back to home.
### Orders
All your orders.
- Tabs for active and past orders.
- Each card shows the order number, status, route and price.
### Order details
Everything about one order.
- Status timeline, addresses, contacts, package, price lines, payment.
- Actions: track, cancel (before a driver accepts), call driver, rate, receipt, report a problem.
### Live tracking
Follow the driver on the map.
- Driver position and direction in real time, route line, ETA.
- Driver card with name, vehicle, plate and call button.
- Change drop-off (once, when the driver has arrived).
### Receipt
Order receipt.
- Opens the full receipt in your language; save as PDF or share.
### AI assistant
Chat with Rush Assistant in English or Arabic.
- Ask about your orders, prices, addresses, balance, points, terms or how to use the app.
- It can perform some actions (for example cancel an order, add an address, rate an order, open a support ticket) and always asks you to confirm first.
### Support
Get help.
- Open a ticket by type: Delay, Damaged package, Payment, Account, Other.
- See your tickets and the replies from the Rush team.
- Contact options.
### Notifications
Updates about your orders and offers.
- Order status changes, driver arrival, payments, promotions.
- Mark as read.
### Profile
Your account hub.
- Edit profile (name, photo).
- Addresses, Payments (cards, balance, loyalty), Invite friends.
- Settings, About, Terms, Privacy, Log out, Delete account.
### Addresses
Saved places.
- List, add, edit and delete addresses; mark Home / Work.
### Payments & wallet
Money in one place.
- Saved cards (add / remove).
- Balance from goods collected for you (Store) and payout requests.
- Loyalty points.
### Invite friends
Share Rush.
- Your invite code and share button; progress toward the reward.
### Settings
App preferences.
- Language (English / Arabic).
- Push notifications on / off.
### About, Terms, Privacy
Information pages.
- App version and company info; the full Terms of Service and Privacy Policy (section 10 and 11).

## 9. Rush AI assistant
The AI button sits next to the support and notification icons on the main screens. It opens a chat with the
Rush Assistant, powered by D-INDEX. It answers in the language you write in and only sees your own data.
It can… | Examples | 
Answer questions about your account | My profile, points, balance, saved addresses, notifications | 
Find and track orders | "Where is my last order?", "Show order RSH-AB12CD" | 
Quote a price | "How much from Dubai Marina to Business Bay by car?" | 
Explain prices, terms and privacy | "What is the minimum order fee?", "Can I send medicines?" | 
Guide you through the app | "How do I order for 3 customers from my shop?" | 
Take actions (after you confirm) | Cancel an order before a driver accepts, add / delete an address, rate an order, change the drop-off, open a support ticket, mark notifications as read, request a balance payout | 
The assistant cannot create a new delivery for you — new orders need the map and payment screens.

## 10. Terms of Service &amp; Disclaimer
Important Notice: By using RUSH delivery services, you acknowledge and agree to the following terms and conditions.
### 1. Service Use
RUSH connects customers with drivers to deliver packages. You agree to provide accurate pickup, drop-off, and package details.
### 2. Payments
Fees, tips, promos, and loyalty redemptions are shown before you confirm. Card and cash rules follow the in-app checkout.
### 3. Prohibited Items
Illegal, dangerous, or restricted items cannot be delivered. Suspicious requests may be cancelled.
### 4. Liability
RUSH acts as an intermediary platform. Package contents and recipient availability remain the customer’s responsibility unless otherwise required by law.
### 5. Acceptance
Creating an account or placing an order confirms that you have read and agreed to these terms.
### Additional service rules
- Orders can be cancelled by the customer only before a driver accepts them.
- Card orders that are not paid within 30 minutes are cancelled automatically.
- The receiver must give the delivery code to complete the delivery. The driver waits up to 15 minutes at the drop-off.
- Packages should be sealed before pickup. The driver may refuse items that are illegal, dangerous, restricted or not as described.
- Goods value collected by a driver is credited to the store balance when the order is completed.
- The drop-off can be changed once after the driver arrives; the extra distance may be charged.

## 11. Privacy Policy
Your privacy: RUSH collects and uses account, location, and order data to operate delivery services securely.
### 1. Data we collect
We collect profile details, phone number, delivery addresses, device tokens, and location while using the app.
### 2. How we use data
Data is used to match orders, support payments, send notifications, improve safety, and provide customer support.
### 3. Sharing
We share necessary trip details with the other party on an order and with processors required to complete payments.
### 4. Security
We apply access controls and encryption in transit. You should keep your device and account credentials secure.
### More detail
- Location is used while you use the app to pick addresses and to show the driver on the map. The receiver and driver see only the details needed for the order (name, phone, address).
- Payments are processed by Stripe. Rush stores only a payment reference, not the card number.
- Phone sign-in is handled by Google Firebase.
- Push notifications use Firebase Cloud Messaging and can be turned off in Settings.
- Maps and routes use Google Maps services.
- AI assistant conversations are processed by D-INDEX and only include your own account and order data.
- Your rights: you can edit your profile, delete saved addresses and delete your account at any time from the app.

## 12. Frequently asked questions
How long does a delivery take?
Rush In Minutes shows an estimate before you pay. For Standard, the time appears after a driver accepts.
Why was my order cancelled?
Most often a card order that was not paid within 30 minutes. You get a notification with the reason.
Can I cancel after a driver accepted?
No, please contact support from the app.
Who can pay in cash?
You (at pickup) or the receiver (at drop-off).
What is the delivery code?
A one-time code sent to the receiver by SMS; the driver needs it to complete the delivery.
How does a store get the money collected from customers?
It is added to the store balance when the order is completed; request a payout from Payments.
How many orders can a store send at once?
Up to 4 from one pickup point.
Which languages are supported?
English and Arabic, everywhere in the app, receipts and the AI assistant.
