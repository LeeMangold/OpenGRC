# OpenGRC Security Policy

## Supported Versions

OpenGRC is a supported application, maintained by OpenGRC, LLC. Most updates are maintenance
fixes, including security fixes for OpenGRC and the packages it depends on.

Fixes are made on the `main` branch. Update to the latest code to receive them. See
[Updating OpenGRC](https://docs.opengrc.com/updating/) for the steps.

## Running OpenGRC in Production

You can run OpenGRC in production, provided you give it a secure environment:

- Keep it off the open internet. Run it on an internal network, or put it behind a VPN or
  zero-trust access.
- Put a web application firewall (WAF) in front of it, and serve it over HTTPS.
- Update often.
- Back up the database, uploaded files and `.env` file, and restrict who can read them.

## Reporting a Vulnerability

At OpenGRC, we take the security of our systems seriously and are committed to ensuring that the OpenGRC platform is safe for everyone to use. If you discover a security vulnerability, we encourage you to report it privately to protect users while the issue is being addressed.

### How to Report a Security Vulnerability

To report a security vulnerability privately:

1. **Use GitHub's Private Security Reporting Feature**  
   OpenGRC leverages GitHub's private security reporting feature, allowing you to confidentially submit security concerns. To report a vulnerability, follow these steps:
   - Go to the [OpenGRC GitHub repository](https://github.com/LeeMangold/OpenGRC).
   - Under the "Security" tab, click on "Report a vulnerability."
   - Provide as much detail as possible regarding the vulnerability, including:
     - Steps to reproduce the issue.
     - Any potential impacts or risks.
     - Your suggestions for remediation (if applicable).

2. **What Happens Next?**
   - After your report is submitted, our team will promptly review the issue and work on a solution.
   - We will communicate with you throughout the process to keep you informed on the status of the vulnerability.
   - If you provided contact information, we may reach out to you for further details or clarifications.
   
3. **Disclosure Policy**
   - We follow a responsible disclosure process. Once the vulnerability has been resolved, we may publicly disclose details of the vulnerability and give credit to the discoverer, if desired.
   - If the issue requires immediate attention to protect users, we will prioritize the release of a fix.

4. **Non-Security Issues**
   - For non-security issues such as bug reports or feature requests, please use the regular GitHub issue tracker instead of the private reporting feature.

We appreciate your responsible disclosure and your efforts in keeping OpenGRC secure!

For any further questions or clarifications, feel free to reach out.
