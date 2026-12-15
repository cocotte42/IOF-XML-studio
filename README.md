IOF-XML File Manipulation Tools

1) A tool designed to generate input files for registering entries in MeOS (or other tools ?). It takes multiple files as input, allowing you to select a base file and map its fields to other files based on priority.
   Example workflow:
   a. Import 3 files:
   	• Base.csv (containing Last Name, First Name, Course, and Gender)
   	• Federal Database (XML)
   	• Rental Chips List (CSV with Last Name and First Name)
   b. Map Base.csv to the XML database and the rental chips CSV using Last Name and First Name.
   c. Generate a new IOF-XML file containing everyone from Base.csv, automatically populated with their chip number from the federal database, or falling back to the rental CSV if not found. You can also automatically generate categories by concatenating the course name from base.cvs and the gender of federal base.

Other tools to come...
