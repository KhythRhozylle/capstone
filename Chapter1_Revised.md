# DANGOP: An Integrated Student Affairs and Services Management and Decision Support System for NORSU

A Capstone Project presented to the Department of Computer Science and Information Technology, Negros Oriental State University (NORSU), in partial fulfillment of the requirements for the degree of Bachelor of Science in Information Technology

**Members:** Rain Virenesse Credo, Khyth Rhozylle S. Ovalo, Bea Lyn C. Pacunla
**Presented to:** Dr. Ryan J. Escorial

---

# Chapter 1

## 1.1 Introduction

Student Affairs and Services (SAS) encompasses programs and activities that support the personal, social, and organizational development of university students. At Negros Oriental State University (NORSU), the Office of the Vice President for Student Affairs and Services (VPSAS) oversees three directorates: (1) Institutional Student Programs and Services (ISPS), which covers programs such as sports development, the university clinic, scholarship and financial assistance, multi-faith services, and student housing; (2) Student Welfare Services (SWS), which covers the Counseling, Assessment, Resources and Enhancement (CARE) Center and student enterprise development; and (3) Student Development Services (SDS), which covers student government, the Board of Discipline and League of Student Organizations, student publication, and international student services. Each of these units delivers its own services, yet the information that students and offices generate is kept in different formats and locations.

As enrollment grows, managing these services becomes more complex. Student requests, appointments, and office records are often kept in separate spreadsheets, paper logs, or messaging channels, which staff must reconcile manually. When data is spread across disconnected systems, information becomes harder to find and reporting becomes slower. The University of Pittsburgh, for example, replaced the separate student information systems of its five campuses with one centralized online system (Educause, 1992). Multi-campus institutions face this problem in particular, because each campus keeps its own records and the central administration cannot easily see them together.

Modern universities address these challenges through integrated digital platforms. A student portal, which Cloudflight (n.d.) describes as a centralized web-based platform that integrates academic and administrative services into a single interface, can bring services that were once scattered across offices into one place. Dashboards for Student Affairs can likewise turn raw data into usable information. The University of Utah's Student Affairs division, for example, worked with its analytics office to build dashboards, updated daily, that show how students engage with campus opportunities and let the division move beyond assumptions toward data-informed decisions (University of Utah, n.d.).

Building on these practices, this study proposes DANGOP, an integrated Student Affairs and Services Management and Decision Support System for NORSU. DANGOP is a web-based system with a companion mobile application that offers the same modules, namely appointment scheduling, document requests, announcements and notifications, office messaging, an office document register, and an executive dashboard for the VPSAS. A public landing page introduces the SAS office, its directorates and units, and its services. DANGOP serves the NORSU campuses from one central database: each student, staff member, request, appointment, announcement, and office record is associated with a campus, so that each campus handles its own services while the VPSAS office can view consolidated information across campuses.

## 1.2 Background of the Study

Higher education institutions that manage student data in separate systems face duplicated records and slow reporting, which is why some universities have moved to centralized systems (Educause, 1992). Without a unified system, staff must update multiple spreadsheets, reconcile data, and compile reports manually, often with delays and errors.

At NORSU, the SAS offices serve students through several units, but their processes are largely handled separately. Students who need to see an office must go there in person to find out its schedule and availability. Requests for documents such as the Good Moral Certificate or SAS clearances are handled office by office, and students have no single place to check the status of a request. Offices that receive and release documents record them in their own logs. Announcements may not reach the intended offices or students promptly, and conversations between students and offices take place across informal channels that are not tied to any office record. NORSU's campuses are in different locations, and each handles student affairs on its own. As a result, the VPSAS office has limited access to consolidated information on how SAS services are being used at each campus and how students rate them.

A centralized student portal addresses part of this problem by letting students reach services such as profile management, requests, appointments, and announcements from one interface, and by supporting communication and administrative workflows within the same system. Offering the portal on both web and mobile devices lets students reach these services wherever they are. Likewise, analytics support planning: the Utah example shows that dashboards on student engagement help a division see how students use its services. A dashboard in DANGOP serves the same purpose for the VPSAS by consolidating figures such as the number of students, appointments, and document requests, and the satisfaction ratings students give to services, and by comparing figures across campuses.

Communication is also central to service delivery. In DANGOP, the Announcements and Notifications module delivers university-wide, campus, or office-specific announcements to their intended audience, shows in-app notifications with unread counters, and sends email copies on a best-effort basis. The mobile application will additionally send alert messages to users' devices. The system also provides direct messaging between students and offices, a global search for offices, services, guides, and records, and documentation guides that explain SAS processes and requirements.

In summary, the literature indicates that a platform that combines a student portal, scheduling, request tracking, communication, and analytics can address the inefficiencies in NORSU's current setup. By designing a web and mobile solution for the VPSAS office and its units across the NORSU campuses, this capstone aims to provide centralized service delivery and decision support for NORSU's student affairs.

## 1.3 Statement of the Problem

The study seeks to design and develop DANGOP, an integrated Student Affairs and Services Management and Decision Support System for NORSU and its campuses, accessible through web and mobile platforms. It addresses the following problems:

1. How can the student affairs services of NORSU be integrated into a centralized web and mobile information system?
2. How can requests, appointments, announcements, and office records be organized by campus, so that each campus manages its own services while the VPSAS office can view all campuses?
3. How can students book and track physical and virtual appointments, and how can staff approve, reschedule, and complete them without double-booking a time slot?
4. How can students request SAS documents, and how can the progress of each request be tracked, with every status change recorded?
5. How can offices record the documents they receive and release in one shared, printable format instead of separate spreadsheets?
6. How can university-wide, campus, and office-specific announcements and notifications reach the intended audience, and only that audience?
7. How can students and offices communicate directly, and how can students and visitors quickly learn about the SAS office, its units and services, and find the right office, service, guide, or record?
8. How can students buy, sell, and inquire about items within the university community through the same system?
9. How can the VPSAS obtain consolidated, current information on service utilization and student satisfaction, such as appointment analytics, document request volume, and feedback ratings, and compare them across campuses?
10. How can role-based access control ensure that students, SAS staff, directors, and the VPSAS see and manage only the information appropriate to their roles and campus?

## 1.4 Objectives of the Study

### General Objective

The general objective of this study is to design and develop DANGOP, an integrated Student Affairs and Services Management and Decision Support System for Negros Oriental State University and its campuses, as a web and mobile application. The system centralizes student service operations, improves the monitoring of student affairs activities, and supports data-driven decision-making by the VPSAS office.

### Specific Objectives

The study specifically aims to:

1. Develop a **Student Portal** where students register, manage their profile, view a personal dashboard, book appointments, request documents, read announcements, receive notifications, and rate the services they received through feedback.
2. Develop an **Appointment Management** module that supports physical and virtual appointments, including office hours and unavailable periods set by each office, one-hour slots that cannot be double-booked, staff approval, rescheduling, status tracking, and calendar (.ics) export.
3. Develop a **Document Request** module where students request SAS documents (Good Moral Certificate, Certificate of Enrollment, SAS Certification, Referral Letter, SAS Clearance, and others) and track each request through the statuses submitted, processing, ready, released, and rejected, with every status change saved in a status history.
4. Develop an **Announcements and Notifications** module for university-wide, campus, and office-specific announcements, with publishing rights limited by role, in-app notifications with unread counters, and best-effort email copies. Student publications (The NORSUnian, HADURAWAN, and NORSU Media) have their own announcement channels.
5. Develop an **Office Document Register** where each office keeps a spreadsheet-style log of documents received and released, with custom columns and statuses, an archive, and print and PDF output.
6. Develop an **Office Chat** module for direct messaging between students and offices, with file and photo attachments and message archiving. Students also use it to report concerns and incidents to the SAS offices, and the landing page's "File Reports and Incidents" option leads to this chat.
7. Develop a **Global Search** feature and **Documentation Guides** that help users find offices, services, guides, and records, and that explain SAS processes and requirements.
8. Develop a **Marketplace** where students can post listings and contact sellers through the system's chat.
9. Develop a **VPSAS Executive Dashboard** that consolidates data from the SAS offices: totals of students, appointments, and document requests; appointments by mode and by status; a comparison of figures across campuses; and satisfaction ratings from student feedback, overall and per unit.
10. Develop **multi-campus support** in which the campus of each student, staff member, appointment, document request, announcement, and office register record is stored, and in which SAS staff manage the records of their own campus while the VPSAS can view all campuses.
11. Develop a **public landing page** that presents the Office of the Vice President for SAS, its three directorates and units, an organizational chart, student services, the latest announcements, the SAS team, and the NORSU campuses, and that leads users to log in or register.
12. Develop a **mobile application** that offers the same modules as the web application and sends alert messages to users' devices.
13. Implement **role-based access control** so that students, SAS staff, directors, and the VPSAS have the permissions appropriate to their roles and campus.
14. Evaluate the system's functionality, usability, reliability, performance efficiency, security, and maintainability through testing and user feedback, to ensure that it meets quality standards.

## 1.5 Significance of the Study

The development of DANGOP will benefit the following stakeholders:

**Vice President for Student Affairs and Services (VPSAS).** The system gives the VPSAS office a centralized dashboard that consolidates information from the SAS offices. This supports monitoring of services at every campus, early identification of issues, and evidence-based planning based on appointment usage, document request volume, and student satisfaction.

**SAS Directors, Unit Heads, and Staff.** Personnel at each campus receive organized tools for their daily work. They can manage appointments and office hours, process document requests, keep the office document register, publish announcements, and respond to students through the system. This reduces paperwork and manual coordination.

**Students.** NORSU students gain a single point of access to SAS services on the web and on their mobile devices. Through the student portal, they can book appointments, request documents and follow their progress, read announcements, receive notifications, message offices, search for services and guides, and give feedback. This convenience improves the student experience and encourages use of SAS services.

**Student Publications.** The student publications (The NORSUnian, HADURAWAN, and NORSU Media) can post announcements through their own channels, which are shown on the landing page and reach students directly.

**University Administration.** Consolidated figures on service utilization and student satisfaction aid resource allocation, policy-making, and accreditation efforts.

**Future Researchers and Developers.** The design and evaluation of DANGOP may serve as a reference for projects on student services information systems. Its multi-campus design may also serve as a starting point for other multi-campus institutions.

## 1.6 Scope and Delimitation

### Scope

This study covers the design and implementation of DANGOP for the NORSU campuses, as a web application and a mobile application. Each campus's students, staff, and records are associated with that campus, and the VPSAS office has a consolidated view across campuses. The system consists of the modules listed in Section 1.4: the Student Portal, Appointment Management, Document Requests, Announcements and Notifications, the Office Document Register, Office Chat, Global Search and Documentation Guides, the Marketplace, multi-campus support, the VPSAS Executive Dashboard, and a public landing page. The mobile application offers the same modules as the web application. The system supports multiple user roles, namely students, SAS staff and unit heads, SAS directors, and the VPSAS with its secretariat, each with role-based permissions. Its focus is the management, monitoring, and reporting of student services: students use the portal to access services, while SAS personnel process requests and maintain records.

### Delimitation

- The system covers the campuses recorded in it. A campus that is not yet recorded must be added by an administrator before it can use DANGOP.
- The system does not replace existing academic or financial systems. Student academic records such as grades and transcripts are out of scope.
- Notifications are shown within the system, with email copies sent on a best-effort basis, and the mobile application sends alert messages to users' devices. SMS notifications are not included.
- Reports and incidents are sent to the offices through Office Chat. The system has no separate case-management or case-tracking module, and confidential counseling records are not stored.
- QR-code generation and verification of issued documents are not yet implemented and are left to future development.
- Performance and security are tested in a laboratory environment, assuming stable internet connectivity. A pilot deployment may be conducted at selected campuses or units to validate functionality before wider use.
- Future enhancements may include QR-code document verification, SMS notifications, and integration with campus ERP systems.

## 1.7 Conceptual Framework

The system follows an Input–Process–Output (IPO) model.

**Input:** Data entered into DANGOP, through the web or mobile application, by users. This includes student profiles and registrations, appointment bookings, document requests, feedback, announcement content, office document records, chat messages, marketplace listings, office hours and unavailable periods, and the campus of each user and record.

**Process:** The system authenticates users and limits their actions according to their roles. Student inputs are stored in one central database, and each record is associated with a campus. Staff work within their own campus, and they approve, reschedule, or complete appointments, update document request statuses, keep office records, and publish announcements. The system checks slot availability to prevent double-booking, records each status change in a history, generates in-app notifications and email copies, and aggregates data for the dashboard.

**Output:** The system produces the following:

1. A VPSAS executive dashboard showing totals, appointment and document request statistics, a comparison across campuses, and satisfaction ratings overall and per unit.
2. Status pages for students, such as appointments, document requests, and notifications.
3. Announcements and in-app notifications, with email copies sent to the intended audience and alert messages sent by the mobile application.
4. Printable and PDF office document registers.
5. Calendar (.ics) files for appointments.

## 1.8 Definition of Terms

**Student Affairs and Services (SAS):** The division of the university responsible for programs and support services that enhance student welfare, development, and campus life.

**Vice President for Student Affairs and Services (VPSAS):** The university official and office that oversees SAS, including the ISPS, SWS, and SDS directorates.

**DANGOP:** The Integrated Student Affairs and Services Management and Decision Support System developed in this study.

**Multi-Campus Platform:** A system that serves several university campuses from one central database, so that each campus manages its own records while the central administration sees them together.

**Decision Support System (DSS):** An information system that provides tools such as dashboards and reports to help administrators make informed decisions based on data.

**Student Portal:** The part of DANGOP where students manage their profile and access services such as appointments, document requests, announcements, and notifications through a single login.

**Appointment Management:** The module that handles the scheduling and tracking of physical and virtual appointments with SAS offices.

**Document Request:** A feature that lets students request official SAS documents and track the request status, with a history of every status change.

**Office Document Register:** A spreadsheet-style log kept by each office of the documents it receives and releases, with custom columns, statuses, archiving, and print and PDF output.

**Announcements and Notifications:** The module for publishing university-wide, campus, or office-specific announcements and for delivering in-app notifications, with best-effort email copies.

**Office Chat:** The messaging feature that lets students and offices exchange messages and attachments within DANGOP.

**Documentation Guides:** Published guides that explain SAS processes and requirements.

**Marketplace:** The feature where students post listings and contact sellers through the system.

**Landing Page:** The public front page of DANGOP that introduces the SAS office, its directorates, units, and services, and the latest announcements.

**Mobile Application:** The companion application of DANGOP that offers the same modules as the web application and sends alert messages to users' devices.

**VPSAS Dashboard:** The executive interface for the VPSAS office that displays consolidated indicators such as totals, appointment statistics, and satisfaction ratings.

**Role-Based Access Control (RBAC):** A security mechanism that limits what users can view and do according to their role.

**CARE Center:** The Counseling, Assessment, Resources and Enhancement Center of NORSU, which provides counseling and support services to students.

**Analytics:** The process of analyzing collected data to identify trends and patterns, such as appointment usage and satisfaction by unit.

## References

Cloudflight. (n.d.). *Why student portals are the backbone of a modern digital campus*. https://cloudflight.io/en/blog/why-student-portals-are-the-backbone-of-a-modern-digital-campus

Educause. (1992). *Bucking the trend: Developing a centralized online student information system in a heterogeneous multicampus environment*. https://library.educause.edu/resources/1992/1/bucking-the-trend-developing-a-centralized-online-student-information-system-in-a-heterogeneous-multicampus-environment

University of Utah. (n.d.). *Data-driven success: New dashboards to enhance the student experience*. @ the U. https://attheu.utah.edu/facultystaff/data-driven-success-new-dashboards-to-enhance-the-student-experience/
